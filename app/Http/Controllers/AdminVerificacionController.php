<?php

namespace App\Http\Controllers;

use App\Jobs\EvaluarProveedorConIA;
use App\Models\VerificacionProveedor;
use App\Services\VerificacionIA\AgenteVerificacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Panel del administrador · Verificación de proveedores con el agente de IA:
 * casos por estado (revisión manual por defecto) con su puntaje, motivos y la comparación
 * registro / teléfono / IA; volver a evaluar; y el acuerdo entre la IA y el administrador.
 * Aprobar y rechazar siguen en AuthController (aprobarProveedor / rechazarProveedor).
 */
class AdminVerificacionController extends Controller
{
    private const ESTADOS = [
        VerificacionProveedor::REVISION_MANUAL,
        VerificacionProveedor::PENDIENTE,
        VerificacionProveedor::RECHAZADO,
        VerificacionProveedor::VERIFICADO,
    ];

    private function esAdmin(): bool
    {
        return JWTAuth::user()?->rol_id === 3;
    }

    public function listar(Request $request)
    {
        if (!$this->esAdmin()) {
            return response()->json(['mensaje' => 'Acceso denegado.'], 403);
        }
        $estado = in_array($request->query('estado'), self::ESTADOS, true) ? $request->query('estado') : VerificacionProveedor::REVISION_MANUAL;

        $verificaciones = VerificacionProveedor::with('usuario.perfilProveedor')
            ->where('estado', $estado)
            ->whereHas('usuario')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get()
            ->map(fn (VerificacionProveedor $v) => $this->caso($v));

        return response()->json([
            'estado' => $estado,
            'modo' => AgenteVerificacion::modo(),
            'conteos' => $this->conteos(),
            'acuerdo' => $this->acuerdo(),
            'verificaciones' => $verificaciones,
        ]);
    }

    /** Vuelve a despachar la evaluación de la IA (p. ej. tras un fallo o para comparar). */
    public function reevaluar($id)
    {
        if (!$this->esAdmin()) {
            return response()->json(['mensaje' => 'Acceso denegado.'], 403);
        }
        $verificacion = VerificacionProveedor::findOrFail($id);
        if (!AgenteVerificacion::aplica($verificacion)) {
            return response()->json([
                'mensaje' => $verificacion->autoriza_ia
                    ? 'El agente de IA está apagado o no tiene claves configuradas.'
                    : 'El proveedor no autorizó el análisis con IA: revísalo manualmente.',
            ], 422);
        }

        // Si nadie ha decidido, vuelve a quedar abierta para que la IA pueda aplicar su resultado
        if ($verificacion->decision !== 'admin' && $verificacion->estado !== VerificacionProveedor::VERIFICADO) {
            $verificacion->update([
                'estado' => AgenteVerificacion::modo() === AgenteVerificacion::MODO_AUTOMATICO
                    ? VerificacionProveedor::PENDIENTE
                    : VerificacionProveedor::REVISION_MANUAL,
                'error_ia' => null,
            ]);
        }
        EvaluarProveedorConIA::encolar($verificacion);

        return response()->json(['mensaje' => 'La IA está evaluando de nuevo los documentos. Actualiza en unos segundos.'], 202);
    }

    private function caso(VerificacionProveedor $v): array
    {
        $usuario = $v->usuario;
        $perfil = $usuario->perfilProveedor?->conDocumentos();
        $telefono = $v->datos_extraidos ?? [];
        $ia = $v->analisis_ia['respuesta']['cedula'] ?? null;
        $nombre = fn (?array $d) => $d ? trim(($d['nombres'] ?? '') . ' ' . ($d['apellidos'] ?? '')) ?: null : null;

        return [
            'id' => $v->id,
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => trim($usuario->nombre . ' ' . $usuario->apellido),
                'email' => $usuario->email,
                'telefono' => $usuario->telefono,
                'esta_aprobado' => (bool) $usuario->esta_aprobado,
            ],
            'categoria' => $perfil?->categoria_servicio,
            'registrado_en' => $v->created_at?->toIso8601String(),
            'estado' => $v->estado,
            'decision' => $v->decision,
            'decidido_en' => $v->decidido_en?->toIso8601String(),
            'nota' => $v->nota,
            'autoriza_ia' => (bool) $v->autoriza_ia,
            'puntuacion_ia' => $v->puntuacion_ia,
            'recomendacion_ia' => $v->recomendacion_ia,
            'motivos' => $v->motivos ?? [],
            'modelo_ia' => $v->modelo_ia,
            'evaluado_ia_en' => $v->evaluado_ia_en?->toIso8601String(),
            'intentos_ia' => $v->intentos_ia,
            'error_ia' => $v->error_ia ? mb_substr($v->error_ia, 0, 300) : null,
            'error_ayuda' => $v->error_ia ? self::explicarError($v->error_ia) : null,
            'porcentaje_coincidencia' => $v->porcentaje_coincidencia,
            'comparacion' => [
                'registro' => ['nombre' => $v->nombre_registro, 'numero' => $v->numero_documento],
                'telefono' => $telefono ? [
                    'nombre' => $nombre($telefono),
                    'numero' => $telefono['numero'] ?? null,
                    'fuente' => $telefono['fuente'] ?? null,
                ] : null,
                'ia' => $ia ? [
                    'nombre' => $nombre($ia),
                    'numero' => $ia['numero'] ?? null,
                    'tipo' => $ia['tipo'] ?? null,
                ] : null,
            ],
            'documentos' => [
                'cedula_frente' => $perfil?->doc_cedula,
                'cedula_reverso' => $perfil?->doc_cedula_reverso,
                'rut' => $perfil?->doc_rut,
                'diploma' => $perfil?->doc_diploma,
            ],
        ];
    }

    /** Traduce el error técnico de la IA a la causa probable y qué hacer. */
    public static function explicarError(string $error): string
    {
        $e = mb_strtolower($error);
        return match (true) {
            str_contains($e, 'documento no encontrado') =>
                'El proceso que evalúa (worker) no encuentra los archivos. En Railway el worker debe correr en el mismo servicio que recibe los registros, o los documentos deben guardarse en un almacenamiento compartido. Los redeploys también borran el disco si no hay un volumen.',
            str_contains($e, 'documento ilegible'), str_contains($e, 'mac is invalid') =>
                'Los documentos no se pueden descifrar: el worker usa una APP_KEY distinta a la del backend. Copia la misma APP_KEY en ambos servicios.',
            str_contains($e, 'no hay claves'), str_contains($e, 'sin claves') =>
                'Faltan las claves de Gemini (GEMINI_API_KEY) en el servicio que procesa la cola.',
            str_contains($e, '401'), str_contains($e, '403'), str_contains($e, 'api key') =>
                'Google rechazó la clave de Gemini: revisa que sea válida y que la API esté habilitada.',
            str_contains($e, '429'), str_contains($e, 'quota'), str_contains($e, 'cuota'), str_contains($e, 'en pausa') =>
                'Se agotó la cuota de Gemini en todas las claves. Espera o agrega la segunda clave.',
            str_contains($e, '503'), str_contains($e, '500'), str_contains($e, 'overloaded'), str_contains($e, 'demand') =>
                'Gemini estaba saturado. Usa "Volver a evaluar" en unos minutos.',
            str_contains($e, 'timed out'), str_contains($e, 'timeout'), str_contains($e, 'tiempo'), str_contains($e, 'too many times') =>
                'La llamada tardó demasiado. Usa "Volver a evaluar"; si se repite, revisa el tamaño de los archivos.',
            str_contains($e, '404'), str_contains($e, 'not found') =>
                'El modelo configurado no existe para esta cuenta: revisa GEMINI_MODELO y GEMINI_MODELOS_RESPALDO.',
            default => 'Revisa los logs del worker. Puedes correr "php artisan verificacion:diagnostico" en el servicio que procesa la cola.',
        };
    }

    private function conteos(): array
    {
        $conteos = VerificacionProveedor::whereHas('usuario')
            ->select('estado', DB::raw('count(*) as total'))
            ->groupBy('estado')
            ->pluck('total', 'estado');

        return collect(self::ESTADOS)->mapWithKeys(fn ($e) => [$e => (int) ($conteos[$e] ?? 0)])->all();
    }

    /** Qué tanto coincide la recomendación de la IA con la decisión del administrador. */
    private function acuerdo(): array
    {
        $filas = DB::table('acuerdos_ia')->select('recomendacion_ia', 'decision_admin')->get();
        $coinciden = fn ($grupo) => $grupo->filter(fn ($f) => $f->recomendacion_ia === $f->decision_admin)->count();
        $aprobados = $filas->where('decision_admin', VerificacionProveedor::VERIFICADO);
        $rechazados = $filas->where('decision_admin', VerificacionProveedor::RECHAZADO);
        $porcentaje = fn ($grupo) => $grupo->count() ? round(100 * $coinciden($grupo) / $grupo->count(), 1) : null;

        return [
            'total' => $filas->count(),
            'porcentaje' => $porcentaje($filas),
            'aprobados' => ['total' => $aprobados->count(), 'porcentaje' => $porcentaje($aprobados)],
            'rechazados' => ['total' => $rechazados->count(), 'porcentaje' => $porcentaje($rechazados)],
        ];
    }
}
