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
            'error_ia' => $v->error_ia ? 'La IA no pudo evaluar los documentos.' : null,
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
