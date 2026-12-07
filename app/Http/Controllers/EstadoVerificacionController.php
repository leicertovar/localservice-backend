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
        ]);
    }
}
