<?php

namespace App\Services\VerificacionIA;

use App\Models\VerificacionProveedor;
use App\Services\ComparadorIdentidad;

/**
 * Decide el estado de la verificación combinando el análisis de Gemini con comprobaciones propias.
 * El modelo nunca decide solo: su puntuación pesa una cuarta parte y su recomendación solo puede
 * endurecer el resultado, nunca aprobar algo que las reglas no aprueban.
 *
 * Puntaje (0–100):
 *   35 identidad   número leído por la IA = número escrito (20) + coincidencia del nombre (15)
 *   25 modelo      puntuacion_modelo de Gemini × 0,25
 *   10 autenticidad sin señales de alteración (−4 por cada una leve; 0 si hay una media o alta)
 *   10 teléfono    la lectura del teléfono (PDF417/MRZ) coincide con la de la IA (5 si no hubo lectura)
 *   10 RUT         de la DIAN y de la misma persona (3 si es de otra persona)
 *   10 diploma     de la misma persona (7) y afín a la categoría (hasta 3)
 *
 * Reglas duras (pesan más que el puntaje):
 *   - no es una cédula colombiana, o ni el número ni el nombre coinciden en ninguna fuente → rechazado;
 *   - cualquier motivo de gravedad media o alta (cédula o archivo repetido en otra cuenta,
 *     alteración, datos que no coinciden…) → como máximo revisión manual.
 */
class EvaluadorProveedor
{
    private const ORDEN = [
        VerificacionProveedor::RECHAZADO => 0,
        VerificacionProveedor::REVISION_MANUAL => 1,
        VerificacionProveedor::VERIFICADO => 2,
    ];

    /** @var list<array{codigo: string, descripcion: string, gravedad: string}> */
    private array $motivos = [];

    /**
     * @param array $analisis respuesta de Gemini (esquema de PromptVerificacion)
     * @param array{cedula_en_otra_cuenta?: bool, archivo_en_otra_cuenta?: bool} $senales comprobaciones del backend
     * @return array{puntuacion: float, estado: string, motivos: list<array>, detalle: array}
     */
    public function evaluar(VerificacionProveedor $verificacion, array $analisis, array $senales = []): array
    {
        $this->motivos = [];
        $cedula = $analisis['cedula'] ?? [];
        $rut = $analisis['rut'] ?? [];
        $diploma = $analisis['diploma'] ?? [];

        $escrito = self::digitos($verificacion->numero_documento);
        $telefono = self::digitos($verificacion->datos_extraidos['numero'] ?? null);
        $ia = self::digitos($cedula['numero'] ?? null);

        // ---- Identidad (35) ----
        $numeroCoincide = $ia && $escrito && $ia === $escrito;
        $puntos = ['identidad' => $numeroCoincide ? 20 : 0];
        if ($ia && $escrito && !$numeroCoincide) {
            $this->motivo('numero_no_coincide', 'El número de cédula que escribió no coincide con el que se lee en el documento.', 'media');
        }
        if (!$ia) {
            $this->motivo('numero_no_legible', 'La IA no pudo leer el número de la cédula.', 'media');
        }

        [, $detalleNombre] = ComparadorIdentidad::comparar(
            (string) $verificacion->nombre_registro,
            $escrito,
            // Sin número igual se compara el nombre (el comparador exige un número no vacío)
            ['numero' => $ia ?? 'sin_numero', 'nombres' => $cedula['nombres'] ?? '', 'apellidos' => $cedula['apellidos'] ?? ''],
        );
        $nombre = (float) ($detalleNombre['porcentaje_nombre'] ?? 0);
        $puntos['identidad'] += round(15 * $nombre / 100, 2);
        if ($nombre < 60) {
            $this->motivo('nombre_no_coincide', 'El nombre del registro no coincide con el de la cédula.', 'media');
        }

        // ---- Modelo (25) ----
        $puntuacionModelo = max(0, min(100, (float) ($analisis['puntuacion_modelo'] ?? 0)));
        $puntos['modelo'] = round($puntuacionModelo * 0.25, 2);

        // ---- Autenticidad (10) ----
        $alteraciones = $cedula['senales_alteracion'] ?? [];
        $graves = array_filter($alteraciones, fn ($a) => in_array($a['gravedad'] ?? '', ['media', 'alta'], true));
        $puntos['autenticidad'] = $graves ? 0 : max(0, 10 - 4 * count($alteraciones));
        foreach ($alteraciones as $alteracion) {
            $this->motivo('alteracion_cedula', (string) ($alteracion['descripcion'] ?? 'Posible alteración de la cédula.'), $alteracion['gravedad'] ?? 'media');
        }

        // ---- Lectura del teléfono (10) ----
        if (!$telefono) {
            $puntos['telefono'] = 5;
        } elseif ($ia && $telefono === $ia) {
            $puntos['telefono'] = 10;
        } else {
            $puntos['telefono'] = 0;
            if ($ia) {
                $this->motivo('lectura_telefono_distinta', 'El número que leyó el teléfono no coincide con el que lee la IA en la foto.', 'media');
            }
        }

        // ---- RUT (10) ----
        $rutValido = ($rut['presente'] ?? false) && ($rut['es_rut_dian'] ?? false);
        $puntos['rut'] = $rutValido ? (($rut['coincide_con_cedula'] ?? false) ? 10 : 3) : 0;
        if (!$rutValido) {
            $this->motivo('rut_invalido', 'El archivo del RUT no parece un RUT de la DIAN.', 'media');
        } elseif (!($rut['coincide_con_cedula'] ?? false)) {
            $this->motivo('rut_otra_persona', 'El RUT no corresponde a la persona de la cédula.', 'media');
        }

        // ---- Diploma (10) ----
        $diplomaValido = ($diploma['presente'] ?? false) && ($diploma['es_diploma_o_certificacion'] ?? false);
        $relacion = $diploma['relacion_categoria'] ?? 'ninguna';
        $puntos['diploma'] = $diplomaValido
            ? (($diploma['coincide_con_cedula'] ?? false) ? 7 : 0) + (['alta' => 3, 'media' => 2, 'baja' => 1][$relacion] ?? 0)
            : 0;
        if (!$diplomaValido) {
            $this->motivo('diploma_invalido', 'El archivo no parece un diploma o una certificación.', 'media');
        } else {
            if (!($diploma['coincide_con_cedula'] ?? false)) {
                $this->motivo('diploma_otra_persona', 'El diploma no está a nombre de la persona de la cédula.', 'media');
            }
            if (in_array($relacion, ['baja', 'ninguna'], true)) {
                $this->motivo('diploma_no_relacionado', 'El diploma tiene poca relación con la categoría del servicio.', 'baja');
            }
        }

        // ---- Comprobaciones del backend ----
        if ($senales['cedula_en_otra_cuenta'] ?? false) {
            $this->motivo('cedula_en_otra_cuenta', 'Ya hay otra cuenta registrada con este número de cédula.', 'alta');
        }
        if ($senales['archivo_en_otra_cuenta'] ?? false) {
            $this->motivo('documento_repetido', 'Uno de los archivos es idéntico al de otra cuenta.', 'alta');
        }

        // ---- Lo que vio la cédula ----
        $esCedula = (bool) ($cedula['es_cedula_colombiana'] ?? false);
        if (!$esCedula) {
            $this->motivo('no_es_cedula', 'El documento no parece una cédula de ciudadanía colombiana.', 'alta');
        }
        if (!($cedula['legible'] ?? false)) {
            $this->motivo('cedula_ilegible', 'La cédula no se lee bien; puede pedirse una foto nueva.', 'media');
        }
        if ($esCedula && !($cedula['frente_y_reverso_coinciden'] ?? true)) {
            $this->motivo('frente_reverso_distintos', 'El frente y el reverso parecen de documentos distintos.', 'alta');
        }

        // Motivos propios del modelo (sin repetir los que ya se agregaron)
        foreach ($analisis['motivos'] ?? [] as $m) {
            $this->motivo((string) ($m['codigo'] ?? 'observacion_ia'), (string) ($m['descripcion'] ?? ''), $m['gravedad'] ?? 'baja');
        }

        // ---- Decisión ----
        $puntuacion = round(min(100, array_sum($puntos)), 2);
        $estado = match (true) {
            $puntuacion >= (float) config('services.verificacion.umbral_aprobacion', 85) => VerificacionProveedor::VERIFICADO,
            $puntuacion >= (float) config('services.verificacion.umbral_revision', 50) => VerificacionProveedor::REVISION_MANUAL,
            default => VerificacionProveedor::RECHAZADO,
        };

        $hayDudas = collect($this->motivos)->contains(fn ($m) => $m['gravedad'] !== 'baja');
        if ($hayDudas) {
            $estado = $this->tope($estado, VerificacionProveedor::REVISION_MANUAL);
        }
        // La recomendación del modelo solo puede endurecer el resultado
        $recomendacion = $analisis['recomendacion'] ?? VerificacionProveedor::REVISION_MANUAL;
        if ($recomendacion !== VerificacionProveedor::VERIFICADO) {
            $estado = $this->tope($estado, VerificacionProveedor::REVISION_MANUAL);
        }
        $ningunaCoincide = !$numeroCoincide && !($telefono && $escrito && $telefono === $escrito) && $nombre < 40;
        if (!$esCedula || $ningunaCoincide) {
            $estado = VerificacionProveedor::RECHAZADO;
        }

        return [
            'puntuacion' => $puntuacion,
            'estado' => $estado,
            'motivos' => $this->ordenarMotivos(),
            'detalle' => [
                'puntos' => $puntos,
                'numero_coincide' => $numeroCoincide,
                'porcentaje_nombre' => $nombre,
                'recomendacion_modelo' => $recomendacion,
            ],
        ];
    }

    private function motivo(string $codigo, string $descripcion, string $gravedad): void
    {
        $codigo = mb_substr(preg_replace('/[^a-z0-9_]/', '_', mb_strtolower($codigo)) ?: 'observacion_ia', 0, 50);
        if (collect($this->motivos)->contains('codigo', $codigo)) {
            return;
        }
        $this->motivos[] = [
            'codigo' => $codigo,
            'descripcion' => mb_substr(trim($descripcion) ?: $codigo, 0, 300),
            'gravedad' => in_array($gravedad, ['baja', 'media', 'alta'], true) ? $gravedad : 'media',
        ];
    }

    /** Graves primero. */
    private function ordenarMotivos(): array
    {
        $peso = ['alta' => 0, 'media' => 1, 'baja' => 2];
        $motivos = $this->motivos;
        usort($motivos, fn ($a, $b) => $peso[$a['gravedad']] <=> $peso[$b['gravedad']]);
        return $motivos;
    }

    private function tope(string $estado, string $maximo): string
    {
        return self::ORDEN[$estado] <= self::ORDEN[$maximo] ? $estado : $maximo;
    }

    private static function digitos(mixed $valor): ?string
    {
        return preg_replace('/\D/', '', (string) $valor) ?: null;
    }
}
