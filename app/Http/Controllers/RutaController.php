<?php

namespace App\Http\Controllers;

use App\Models\SolicitudServicio;
use App\Services\RutaNoDisponible;
use App\Services\Rutas;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;

class RutaController extends Controller
{
    /**
     * Camino desde donde está el proveedor hasta el punto que marcó el cliente. Solo con trato: antes
     * de aceptar, el proveedor no puede conocer el punto exacto (ver SolicitudServicioController::cuidarDatos).
     */
    public function calcular(Request $request, Rutas $rutas, $id)
    {
        $datos = $request->validate([
            'latitud' => 'required|numeric|between:-90,90',
            'longitud' => 'required|numeric|between:-180,180',
        ]);

        $solicitud = SolicitudServicio::where('id', $id)->where('proveedor_id', JWTAuth::user()?->id)->first();
        if (!$solicitud) {
            return response()->json(['mensaje' => 'Solicitud no encontrada.'], 404);
        }
        if (!in_array($solicitud->estado, ['aceptada', 'en_curso'], true)) {
            return response()->json(['mensaje' => 'La ruta está disponible cuando el servicio está aceptado.', 'estado' => $solicitud->estado], 409);
        }
        if ($solicitud->latitud === null || $solicitud->longitud === null) {
            return response()->json(['mensaje' => 'El cliente no marcó el punto en el mapa.'], 422);
        }

        try {
            return response()->json($rutas->calcular(
                (float) $datos['latitud'],
                (float) $datos['longitud'],
                (float) $solicitud->latitud,
                (float) $solicitud->longitud
            ));
        } catch (RutaNoDisponible $e) {
            return response()->json(['mensaje' => $e->getMessage()], $e->getCode());
        }
    }
}
