<?php

namespace App\Http\Controllers;

use App\Models\VerificacionProveedor;
use Illuminate\Http\Request;

/**
 * Estado de la solicitud del proveedor para la app (pantalla P13), antes de que pueda iniciar sesión.
 * Se consulta con un enlace firmado que el backend entrega al registrarse o al intentar entrar sin
 * estar aprobado: no expone datos personales, solo el estado.
 */
class EstadoVerificacionController extends Controller
{
    public function mostrar(Request $request, $id)
    {
        if (!$request->hasValidRelativeSignature()) {
            return response()->json(['mensaje' => 'El enlace venció. Inicia sesión para ver el estado de tu solicitud.'], 403);
        }

        $verificacion = VerificacionProveedor::with('usuario')->find($id);
        if (!$verificacion || !$verificacion->usuario) {
            return response()->json(['mensaje' => 'No encontramos tu solicitud.'], 404);
        }

        $aprobado = (bool) $verificacion->usuario->esta_aprobado;
        return response()->json([
            // pendiente (la IA está analizando) · revision_manual · verificado · rechazado
            'estado' => $aprobado ? VerificacionProveedor::VERIFICADO : $verificacion->estado,
            'revisada_por_ia' => (bool) $verificacion->autoriza_ia,
            'puede_iniciar_sesion' => $aprobado,
            'correo_soporte' => config('legal.correo'),
            'actualizado_en' => $verificacion->updated_at?->toIso8601String(),
            // Figma P13: puntaje de confianza y comprobaciones generales, solo cuando la IA ya evaluó
            'puntuacion' => $this->evaluada($verificacion) ? (int) round((float) $verificacion->puntuacion_ia) : null,
            'comprobaciones' => $this->evaluada($verificacion) ? $this->comprobaciones($verificacion->motivos ?? []) : [],
        ]);
    }

    private function evaluada(VerificacionProveedor $v): bool
    {
        return $v->autoriza_ia && $v->puntuacion_ia !== null && $v->estado !== VerificacionProveedor::PENDIENTE;
    }

    /**
     * Agrupa los motivos internos en cuatro comprobaciones generales. A propósito no se dice cuál
     * motivo exacto falló, para no orientar a quien intente pasar documentos falsos.
     */
    private function comprobaciones(array $motivos): array
    {
        $codigos = collect($motivos)->filter(fn ($m) => ($m['gravedad'] ?? 'baja') !== 'baja')->pluck('codigo');
        $grupos = [
            'Documento legible y auténtico' => ['no_es_cedula', 'cedula_ilegible', 'frente_reverso_distintos', 'alteracion_cedula'],
            'Datos coinciden con el registro' => ['numero_no_coincide', 'numero_no_legible', 'nombre_no_coincide', 'lectura_telefono_distinta'],
            'RUT y diploma a tu nombre' => ['rut_invalido', 'rut_otra_persona', 'diploma_invalido', 'diploma_otra_persona'],
            'Sin registros duplicados' => ['cedula_en_otra_cuenta', 'documento_repetido'],
        ];

        return collect($grupos)
            ->map(fn ($lista, $texto) => ['texto' => $texto, 'ok' => $codigos->intersect($lista)->isEmpty()])
            ->values()
            ->all();
    }
}
