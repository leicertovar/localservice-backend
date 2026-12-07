<?php

namespace App\Services\VerificacionIA;

use App\Models\DocumentoVerificacion;
use App\Models\EvaluacionIA;
use App\Models\VerificacionProveedor;
use App\Services\DecisionesVerificacion;
use App\Services\DocumentosCifrados;
use Illuminate\Support\Facades\Log;

/**
 * Agente de verificación: envía los documentos del proveedor a Gemini, combina su análisis con las
 * comprobaciones del backend (EvaluadorProveedor), guarda la evaluación y aplica el resultado según
 * VERIFICACION_MODO:
 *   - sombra: solo registra lo que la IA habría decidido; el administrador decide todo;
 *   - automatico: verifica sola; los rechazos van a revisión manual salvo VERIFICACION_RECHAZO_AUTOMATICO.
 */
class AgenteVerificacion
{
    public const MODO_APAGADO = 'apagado';
    public const MODO_SOMBRA = 'sombra';
    public const MODO_AUTOMATICO = 'automatico';

    /** Límite de la petición en línea de Gemini (~20 MB en base64): se deja margen. */
    private const MAX_BYTES = 14 * 1024 * 1024;

    /** Si hay que quitar documentos por tamaño, se quitan en este orden (la cédula nunca). */
    private const PRESCINDIBLES = ['diploma', 'rut'];

    private const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif', 'application/pdf'];

    public function __construct(
        private ClienteGemini $gemini = new ClienteGemini(),
        private EvaluadorProveedor $evaluador = new EvaluadorProveedor(),
    ) {}

    public static function modo(): string
    {
        $modo = config('services.verificacion.modo', self::MODO_SOMBRA);
        return in_array($modo, [self::MODO_APAGADO, self::MODO_SOMBRA, self::MODO_AUTOMATICO], true) ? $modo : self::MODO_SOMBRA;
    }

    /** ¿Esta verificación la debe evaluar la IA? (autorización del proveedor, modo y claves) */
    public static function aplica(VerificacionProveedor $verificacion): bool
    {
        return $verificacion->autoriza_ia
            && self::modo() !== self::MODO_APAGADO
            && count(config('services.gemini.claves', [])) > 0;
    }

    /**
     * Evalúa y aplica el resultado. Lanza ErrorGemini si la llamada falla (el job decide si reintenta).
     */
    public function evaluar(VerificacionProveedor $verificacion): EvaluacionIA
    {
        $verificacion->loadMissing('usuario.perfilProveedor');
        $verificacion->increment('intentos_ia');

        [$documentos, $omitidos] = $this->documentos($verificacion->usuario_id);
        $huellas = array_map(fn ($d) => $d['sha256'], $documentos);
        $categoria = (string) ($verificacion->usuario?->perfilProveedor?->categoria_servicio ?? 'Otro');

        try {
            $resultado = $this->gemini->generar(
                PromptVerificacion::sistema(),
                PromptVerificacion::partes($documentos, $categoria),
                PromptVerificacion::esquema(),
            );
        } catch (ErrorGemini $e) {
            EvaluacionIA::create([
                'verificacion_id' => $verificacion->id,
                'modelo' => $this->gemini->modelo(),
                'version_prompt' => PromptVerificacion::VERSION,
                'huellas' => $huellas,
                'error' => mb_substr($e->getMessage(), 0, 1000),
            ]);
            throw $e;
        }

        $evaluacion = $this->evaluador->evaluar($verificacion, $resultado['datos'], $this->senales($verificacion, $huellas));
        $motivos = $evaluacion['motivos'];
        if ($omitidos) {
            array_unshift($motivos, [
                'codigo' => 'documento_muy_grande',
                'descripcion' => 'No se pudo analizar: ' . implode(', ', $omitidos) . ' (archivo muy pesado).',
                'gravedad' => 'media',
            ]);
            $evaluacion['estado'] = $evaluacion['estado'] === VerificacionProveedor::VERIFICADO
                ? VerificacionProveedor::REVISION_MANUAL
                : $evaluacion['estado'];
        }

        $registro = EvaluacionIA::create([
            'verificacion_id' => $verificacion->id,
            'modelo' => $resultado['modelo'],
            'version_prompt' => PromptVerificacion::VERSION,
            'clave' => $resultado['clave'],
            'huellas' => $huellas,
            'respuesta' => $resultado['datos'],
            'puntuacion_modelo' => $resultado['datos']['puntuacion_modelo'] ?? null,
            'puntuacion_final' => $evaluacion['puntuacion'],
            'estado_propuesto' => $evaluacion['estado'],
            'motivos' => $motivos,
            'tokens_entrada' => $resultado['tokens_entrada'],
            'tokens_salida' => $resultado['tokens_salida'],
            'latencia_ms' => $resultado['latencia_ms'],
        ]);

        $verificacion->update([
            'puntuacion_ia' => $evaluacion['puntuacion'],
            'analisis_ia' => ['respuesta' => $resultado['datos'], 'detalle' => $evaluacion['detalle']],
            'motivos' => $motivos,
            'recomendacion_ia' => $evaluacion['estado'],
            'modelo_ia' => $resultado['modelo'],
            'evaluado_ia_en' => now(),
            'error_ia' => null,
        ]);

        $this->aplicar($verificacion->fresh('usuario.perfilProveedor'), $evaluacion['estado']);

        return $registro;
    }

    /**
     * La IA no pudo evaluar (falló tras los reintentos, bloqueo o respuesta inválida):
     * el caso pasa a revisión manual con el motivo. Nunca queda atascado en "pendiente".
     */
    public static function registrarFallo(VerificacionProveedor $verificacion, string $error): void
    {
        $motivos = $verificacion->motivos ?? [];
        if (!collect($motivos)->contains('codigo', 'ia_no_disponible')) {
            array_unshift($motivos, ['codigo' => 'ia_no_disponible', 'descripcion' => 'La IA no pudo evaluar los documentos.', 'gravedad' => 'media']);
        }
        $verificacion->update([
            'error_ia' => mb_substr($error, 0, 1000),
            'motivos' => $motivos,
            'estado' => $verificacion->estado === VerificacionProveedor::PENDIENTE ? VerificacionProveedor::REVISION_MANUAL : $verificacion->estado,
        ]);
        Log::warning("Verificación {$verificacion->id}: la IA no pudo evaluar ({$error}).");
    }

    /** Aplica el estado propuesto según el modo, salvo que el administrador ya haya decidido. */
    private function aplicar(VerificacionProveedor $verificacion, string $propuesto): void
    {
        $decididaPorAdmin = $verificacion->decision === 'admin';
        $abierta = in_array($verificacion->estado, [VerificacionProveedor::PENDIENTE, VerificacionProveedor::REVISION_MANUAL], true);
        if ($decididaPorAdmin || !$abierta || !$verificacion->usuario) {
            return;
        }

        if (self::modo() !== self::MODO_AUTOMATICO) {
            // Sombra: el administrador decide; solo se saca de "pendiente" si hiciera falta
            $verificacion->update(['estado' => VerificacionProveedor::REVISION_MANUAL]);
            return;
        }

        match (true) {
            $propuesto === VerificacionProveedor::VERIFICADO => DecisionesVerificacion::aprobar($verificacion->usuario, 'automatica'),
            $propuesto === VerificacionProveedor::RECHAZADO && config('services.verificacion.rechazo_automatico')
                => DecisionesVerificacion::rechazarAutomaticamente($verificacion->usuario),
            default => $verificacion->update(['estado' => VerificacionProveedor::REVISION_MANUAL]),
        };
    }

    /**
     * Último archivo de cada tipo, descifrado. Si no caben en una petición, se omiten el diploma y
     * luego el RUT.
     *
     * @return array{0: array<string, array{mime: string, contenido: string, sha256: string}>, 1: list<string>}
     */
    private function documentos(string $usuarioId): array
    {
        $documentos = [];
        $porTipo = DocumentoVerificacion::where('usuario_id', $usuarioId)->orderByDesc('id')->get()->unique('tipo');
        foreach (array_keys(PromptVerificacion::DOCUMENTOS) as $tipo) {
            $doc = $porTipo->firstWhere('tipo', $tipo);
            if ($doc && in_array($doc->mime, self::MIMES, true)) {
                $documentos[$tipo] = ['mime' => $doc->mime, 'contenido' => DocumentosCifrados::leer($doc), 'sha256' => $doc->sha256];
            }
        }

        $omitidos = [];
        $total = fn () => array_sum(array_map(fn ($d) => strlen($d['contenido']), $documentos));
        foreach (self::PRESCINDIBLES as $tipo) {
            if ($total() > self::MAX_BYTES && isset($documentos[$tipo])) {
                unset($documentos[$tipo]);
                $omitidos[] = $tipo === 'rut' ? 'el RUT' : 'el diploma';
            }
        }

        return [$documentos, $omitidos];
    }

    /** Comprobaciones propias del backend, hechas al momento de evaluar. */
    private function senales(VerificacionProveedor $verificacion, array $huellas): array
    {
        return [
            'cedula_en_otra_cuenta' => $verificacion->numero_documento_hash !== null
                && VerificacionProveedor::where('numero_documento_hash', $verificacion->numero_documento_hash)
                    ->where('usuario_id', '!=', $verificacion->usuario_id)->exists(),
            'archivo_en_otra_cuenta' => $huellas !== []
                && DocumentoVerificacion::whereIn('sha256', array_values($huellas))
                    ->where('usuario_id', '!=', $verificacion->usuario_id)->exists(),
        ];
    }
}
