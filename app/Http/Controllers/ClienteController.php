<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\PerfilCliente;
use Tymon\JWTAuth\Facades\JWTAuth;

class ClienteController extends Controller
{
    /**
     * Actualiza el perfil del cliente autenticado, incluyendo foto de perfil opcional.
     */
    public function actualizarPerfil(Request $request)
    {
        $usuario = JWTAuth::user();

        if (!$usuario || $usuario->rol_id !== 1) {
            return response()->json(['mensaje' => 'No autorizado.'], 401);
        }

        $datos = $request->validate([
            'nombre' => 'required|string|max:255',
            'apellido' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:255|unique:usuarios,telefono,' . $usuario->id,
            'email' => 'required|email|max:255|unique:usuarios,email,' . $usuario->id,
            'direccion' => 'nullable|string|max:255',
            'ciudad' => 'nullable|string|max:255',
            'foto_perfil' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        $usuario->update([
            'nombre' => $datos['nombre'],
            'apellido' => $datos['apellido'] ?? null,
            'telefono' => $datos['telefono'] ?? null,
            'email' => $datos['email'],
        ]);

        $datosPerfil = ['direccion' => $datos['direccion'] ?? null];

        // La ciudad solo cambia si se envía (se elige con la ubicación en PUT /cliente/ubicacion)
        if ($request->has('ciudad')) {
            $datosPerfil['ciudad'] = $datos['ciudad'] ?? null;
        }

        if ($request->hasFile('foto_perfil')) {
            $archivo = $request->file('foto_perfil');
            $nombre = time() . '_' . preg_replace('/\s+/', '_', $archivo->getClientOriginalName());
            $ruta = $archivo->storeAs('fotos_perfil', $nombre, 'public');
            $datosPerfil['foto_perfil'] = '/storage/' . $ruta;
        }

        PerfilCliente::updateOrCreate(
            ['usuario_id' => $usuario->id],
            $datosPerfil
        );

        $usuario->load(['rol', 'perfilCliente']);

        return response()->json([
            'mensaje' => 'Perfil actualizado correctamente.',
            'usuario' => $usuario,
        ]);
    }

    /**
     * Dónde busca expertos el cliente. "manual": el punto que marcó en el mapa. "gps": la del
     * dispositivo; en ese caso solo se guarda la ciudad, nunca las coordenadas (política de datos).
     */
    public function ubicacion(Request $request)
    {
        $usuario = JWTAuth::user();
        if (!$usuario || $usuario->rol_id !== 1) {
            return response()->json(['mensaje' => 'Solo para clientes.'], 403);
        }
        $datos = $request->validate([
            'modo' => 'required|in:gps,manual',
            'ciudad' => 'nullable|required_if:modo,manual|string|max:255',
            'latitud' => 'nullable|required_if:modo,manual|numeric|between:-90,90',
            'longitud' => 'nullable|required_if:modo,manual|numeric|between:-180,180',
        ], [
            'ciudad.required_if' => 'Elige tu ciudad.',
            'latitud.required_if' => 'Marca el punto en el mapa.',
            'longitud.required_if' => 'Marca el punto en el mapa.',
        ]);
        $manual = $datos['modo'] === 'manual';
        PerfilCliente::updateOrCreate(['usuario_id' => $usuario->id], [
            'ubicacion_modo' => $datos['modo'],
            'ciudad' => $datos['ciudad'] ?? null,
            'latitud' => $manual ? $datos['latitud'] : null,
            'longitud' => $manual ? $datos['longitud'] : null,
        ]);

        return response()->json(['mensaje' => 'Ubicación guardada.', 'usuario' => $usuario->load(['rol', 'perfilCliente'])]);
    }

    /** Barra inferior de la app: el cliente elige entre Tienda y Mapa. */
    public function preferencias(Request $request)
    {
        $usuario = JWTAuth::user();
        if (!$usuario || $usuario->rol_id !== 1) {
            return response()->json(['mensaje' => 'Solo para clientes.'], 403);
        }
        $datos = $request->validate(['pestana_inferior' => 'required|in:tienda,mapa'], ['pestana_inferior.in' => 'Elige Tienda o Mapa.']);
        PerfilCliente::updateOrCreate(['usuario_id' => $usuario->id], $datos);

        return response()->json(['mensaje' => 'Barra inferior actualizada.', 'usuario' => $usuario->load(['rol', 'perfilCliente'])]);
    }
}
