<?php

namespace App\Services\VerificacionIA;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Llamadas a la API de Gemini (generateContent) con salida estructurada (JSON con esquema).
 *
 * Rotación de claves: cada llamada empieza por la clave siguiente a la anterior (turno compartido
 * en la caché, así reparte la carga entre las cuentas aunque haya varios workers). Si una clave
 * responde sin cuota (429), sin permiso (401/403) o con un error del servidor, se pausa un rato y
 * se intenta con la otra. Nunca se registra ni se guarda la clave: solo su número (1, 2…).
 *
 * Modelos de respaldo: si el modelo principal está saturado (5xx o sin respuesta) o ya no existe
 * (404), la misma llamada se repite con el siguiente de GEMINI_MODELOS_RESPALDO. La saturación es
 * del modelo, no de la cuenta, así que en ese caso no se pausa la clave.
 */
class ClienteGemini
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    /** Segundos que se deja descansar una clave según el error. */
    private const PAUSAS = ['cuota' => 60, 'permiso' => 600];

    /** @var list<string> modelo principal y respaldos, en orden */
    private array $modelos;

    /**
     * @param list<string>|null $claves
     * @param string|list<string>|null $modelos un modelo o la lista en orden de preferencia
     */
    public function __construct(
        private ?array $claves = null,
        string|array|null $modelos = null,
        private ?int $timeout = null,
    ) {
        $this->claves ??= config('services.gemini.claves', []);
        $this->modelos = array_values(array_unique(array_filter((array) ($modelos ?? [
            config('services.gemini.modelo'),
            ...config('services.gemini.respaldos', []),
        ]))));
        $this->timeout ??= config('services.gemini.timeout', 60);
    }

    /** Modelo principal. */
    public function modelo(): string
    {
        return $this->modelos[0] ?? '';
    }

    public function configurado(): bool
    {
        return count($this->claves) > 0;
    }

    /**
     * @param string $sistema instrucciones del sistema
     * @param list<array> $partes partes del mensaje del usuario ({text} o {inline_data})
     * @param array $esquema JSON Schema de la respuesta
     * @return array{datos: array, clave: int, modelo: string, tokens_entrada: ?int, tokens_salida: ?int, latencia_ms: int}
     *
     * @throws ErrorGemini
     */
    public function generar(string $sistema, array $partes, array $esquema): array
    {
        if (!$this->configurado()) {
            throw new ErrorGemini('No hay claves de Gemini configuradas.', ErrorGemini::CONFIGURACION);
        }

        $cuerpo = [
            'systemInstruction' => ['parts' => [['text' => $sistema]]],
            'contents' => [['role' => 'user', 'parts' => $partes]],
            'generationConfig' => [
                'temperature' => 0,
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $esquema,
            ],
        ];

        $ultimoError = null;
        foreach ($this->modelos as $modelo) {
            foreach ($this->ordenDeClaves() as $indice) {
                $inicio = hrtime(true);
                try {
                    $respuesta = Http::withHeaders(['x-goog-api-key' => $this->claves[$indice]])
                        ->timeout($this->timeout)
                        ->connectTimeout(10)
                        ->acceptJson()
                        ->post(sprintf(self::URL, $modelo), $cuerpo);
                } catch (ConnectionException $e) {
                    // Sin respuesta a tiempo: casi siempre el modelo está saturado → siguiente modelo
                    $ultimoError = new ErrorGemini("Sin respuesta de $modelo: " . $e->getMessage(), ErrorGemini::TEMPORAL);
                    continue 2;
                }
                $latencia = (int) ((hrtime(true) - $inicio) / 1e6);
                $estado = $respuesta->status();

                if ($estado === 429 || $estado === 401 || $estado === 403) {
                    // Problema de la cuenta: se pausa esta clave y se prueba la otra
                    $this->pausar($indice, $estado === 429 ? 'cuota' : 'permiso');
                    Log::warning('Gemini: la clave ' . ($indice + 1) . " respondió $estado; se intenta con otra.");
                    $ultimoError = new ErrorGemini("Gemini respondió $estado: " . $this->mensajeError($respuesta->json()), ErrorGemini::TEMPORAL);
                    continue;
                }
                if ($estado >= 500 || $estado === 404) {
                    // Modelo saturado o retirado: se prueba el siguiente modelo
                    Log::warning("Gemini: $modelo respondió $estado; se intenta con el modelo de respaldo.");
                    $ultimoError = new ErrorGemini("$modelo respondió $estado: " . $this->mensajeError($respuesta->json()), ErrorGemini::TEMPORAL);
                    continue 2;
                }
                if ($respuesta->failed()) {
                    // 400 y similares: la petición está mal, otra clave u otro modelo no lo arreglan
                    throw new ErrorGemini("Gemini rechazó la petición ($estado): " . $this->mensajeError($respuesta->json()), ErrorGemini::PETICION);
                }

                return $this->leerRespuesta($respuesta->json() ?? [], $indice, $latencia, $modelo);
            }
        }

        throw $ultimoError ?? new ErrorGemini('Todas las claves de Gemini están en pausa.', ErrorGemini::TEMPORAL);
    }

    /** Claves en el orden a probar: empieza por la del turno y deja al final las que están en pausa. */
    private function ordenDeClaves(): array
    {
        $total = count($this->claves);
        $turno = (int) Cache::increment('gemini:turno');
        $orden = [];
        for ($i = 0; $i < $total; $i++) {
            $orden[] = ($turno + $i) % $total;
        }

        $activas = array_values(array_filter($orden, fn ($i) => !Cache::has($this->clavePausa($i))));
        $enPausa = array_values(array_diff($orden, $activas));

        // Si todas están en pausa, igual se prueba (la pausa es una precaución, no un bloqueo)
        return [...$activas, ...$enPausa];
    }

    private function pausar(int $indice, string $motivo): void
    {
        Cache::put($this->clavePausa($indice), $motivo, self::PAUSAS[$motivo]);
    }

    /** La pausa se identifica por la huella de la clave: si se cambia una clave, la pausa no la afecta. */
    private function clavePausa(int $indice): string
    {
        return 'gemini:pausa:' . substr(hash('sha256', $this->claves[$indice]), 0, 16);
    }

    private function leerRespuesta(array $json, int $indice, int $latencia, string $modelo): array
    {
        if ($bloqueo = $json['promptFeedback']['blockReason'] ?? null) {
            throw new ErrorGemini("Gemini bloqueó la petición: $bloqueo", ErrorGemini::BLOQUEADO);
        }

        $candidato = $json['candidates'][0] ?? null;
        $fin = $candidato['finishReason'] ?? null;
        if (in_array($fin, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII', 'RECITATION'], true)) {
            throw new ErrorGemini("Gemini bloqueó la respuesta: $fin", ErrorGemini::BLOQUEADO);
        }

        $texto = collect($candidato['content']['parts'] ?? [])
            ->reject(fn ($parte) => $parte['thought'] ?? false)
            ->pluck('text')
            ->implode('');
        $datos = json_decode($texto, true);
        if (!is_array($datos)) {
            throw new ErrorGemini('Gemini no devolvió un JSON válido' . ($fin && $fin !== 'STOP' ? " ($fin)" : '') . '.', ErrorGemini::RESPUESTA);
        }

        return [
            'datos' => $datos,
            'clave' => $indice + 1,
            'modelo' => $json['modelVersion'] ?? $modelo,
            'tokens_entrada' => $json['usageMetadata']['promptTokenCount'] ?? null,
            'tokens_salida' => isset($json['usageMetadata']['candidatesTokenCount'])
                ? $json['usageMetadata']['candidatesTokenCount'] + ($json['usageMetadata']['thoughtsTokenCount'] ?? 0)
                : null,
            'latencia_ms' => $latencia,
        ];
    }

    private function mensajeError(?array $json): string
    {
        return mb_substr((string) ($json['error']['message'] ?? 'sin detalle'), 0, 300);
    }
}
