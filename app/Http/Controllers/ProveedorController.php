<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Usuario;
use App\Models\PerfilProveedor;
use App\Models\Producto;
use App\Services\AcuerdoJusto;
use App\Services\Planes;
use App\Support\Imagenes;
use Tymon\JWTAuth\Facades\JWTAuth;

class ProveedorController extends Controller
{
    /**
     * Obtiene el listado de todos los proveedores registrados.
     * 
     * @return \Illuminate\Http\JsonResponse
     */
    public function listarProveedores()
    {
        // Obtener los proveedores (rol_id = 2) aprobados por el administrador, con su perfil
        $proveedores = Usuario::where('rol_id', 2)
            ->where('esta_aprobado', true)
            // Cuentas pausadas, eliminadas o con una medida vigente no aparecen en las búsquedas
            ->whereNull('desactivado_en')
            ->whereNull('eliminado_en')
            ->whereNotIn('id', AcuerdoJusto::ocultos())
            ->with('perfilProveedor')
            ->get();

        $planes = Planes::claves($proveedores->pluck('id'));
        $conTienda = Producto::whereIn('usuario_id', $proveedores->pluck('id'))->where('esta_activo', true)
            ->distinct()->pluck('usuario_id')->flip();

        // Servicios activos de cada proveedor, para buscar también por lo que ofrece
        $servicios = \App\Models\Servicio::whereIn('usuario_id', $proveedores->pluck('id'))
            ->where('esta_activo', true)
            ->get(['usuario_id', 'nombre', 'descripcion', 'categoria'])
            ->groupBy('usuario_id');

        // Mapear al formato que espera el frontend
        $respuesta = $proveedores->map(function($p) use ($servicios, $planes, $conTienda) {
            $perfil = $p->perfilProveedor;
            $plan = $planes[$p->id] ?? 'base';
            return [
                'id' => $p->id,
                'name' => trim("{$p->nombre} {$p->apellido}"),
                'category' => $perfil?->categoria_servicio ?? 'General',
                'rating' => (float)($perfil?->calificacion ?? 5.0),
                'reviews' => (int)($perfil?->total_resenas ?? 0),
                'price' => $perfil?->precio_por_hora ? "$" . number_format($perfil->precio_por_hora, 0, ',', '.') . "/hora" : 'Precio base',
                'location' => $perfil?->ciudad ?? 'Buenaventura',
                'available' => true,
                'foto_perfil' => $perfil?->foto_perfil ?? null,
                // Campos numéricos para la app móvil (filtros y tarjetas)
                'precio_por_hora' => (float)($perfil?->precio_por_hora ?? 0),
                'anios_experiencia' => (int)($perfil?->anios_experiencia ?? 0),
                'esta_verificado' => (bool)($perfil?->esta_verificado ?? false),
                // Zona de trabajo declarada por el proveedor
                'radio_cobertura_km' => $perfil?->radio_cobertura_km,
                'barrios_cobertura' => $perfil?->barrios_cobertura ?? [],
                // Para la búsqueda por palabras clave (app móvil)
                'biografia' => $perfil?->biografia,
                'habilidades' => $perfil?->habilidades,
                'servicios' => ($servicios[$p->id] ?? collect())->map(fn ($s) => [
                    'nombre' => $s->nombre,
                    'descripcion' => $s->descripcion,
                    'categoria' => $s->categoria,
                ])->values(),
                'latitud' => $perfil?->latitud,
                'longitud' => $perfil?->longitud,
                'tiene_tienda' => isset($conTienda[$p->id]),
                // Posición con prioridad: siempre se muestra con la etiqueta "Destacado"
                'destacado' => Planes::esDestacado($plan, (float) $perfil?->calificacion),
                'prioridad' => (int) config("planes.{$plan}.prioridad", 0),
            ];
        });

        return response()->json($respuesta
            ->sortBy(fn ($p) => [$p['destacado'] ? -$p['prioridad'] : 0, -$p['rating']])
            ->values());
    }

    /**
     * Obtiene el perfil público de un proveedor por su ID, junto con sus servicios activos.
     * 
     * @param string $id Identificador del usuario proveedor.
     * @return \Illuminate\Http\JsonResponse
     */
    public function obtenerPerfilProveedor($id)
    {
        // Buscar el usuario con su perfil de proveedor
        $proveedor = Usuario::with('perfilProveedor')->find($id);

        // Validar que el usuario exista y tenga el rol de proveedor (rol_id = 2)
        if (!$proveedor || $proveedor->rol_id !== 2) {
            return response()->json([
                'mensaje' => 'Proveedor no encontrado.'
            ], 404);
        }

        // Obtener los servicios activos asociados a este proveedor
        $servicios = $proveedor->id ? \App\Models\Servicio::where('usuario_id', $proveedor->id)
            ->where('esta_activo', true)
            ->with('imagenesVisibles:id,servicio_id,ruta,orden')
            ->get() : [];

        // Ruta pública: nunca exponer los documentos de identidad ni la nota de rechazo
        $proveedor->perfilProveedor?->makeHidden([
            'doc_cedula', 'doc_rut', 'doc_diploma', 'url_documento', 'nota_rechazo',
        ]);

        return response()->json([
            'id' => $proveedor->id,
            'nombre' => $proveedor->nombre,
            'apellido' => $proveedor->apellido,
            // El correo y el teléfono no se publican: se ven en la solicitud cuando hay un trato en firme
            'destacado' => Planes::esDestacado(Planes::clave($proveedor->id), (float) $proveedor->perfilProveedor?->calificacion),
            'tiene_tienda' => Producto::where('usuario_id', $proveedor->id)->where('esta_activo', true)->exists(),
            'perfil_proveedor' => $proveedor->perfilProveedor,
            'servicios' => $servicios
        ]);
    }

    /**
     * Actualiza el perfil del proveedor autenticado.
     * 
     * @param \Illuminate\Http\Request $request Petición HTTP con los datos a actualizar.
     * @return \Illuminate\Http\JsonResponse
     */
    public function actualizarPerfilProveedor(Request $request)
    {
        // Obtener el usuario proveedor actualmente autenticado
        $usuario = JWTAuth::user();

        if (!$usuario || $usuario->rol_id !== 2) {
            return response()->json([
                'mensaje' => 'No autorizado o no es un proveedor.'
            ], 401);
        }

        // Validar los datos de entrada
        $datosValidados = $request->validate([
            'nombre' => 'required|string|max:255',
            'apellido' => 'nullable|string|max:255',
            'telefono' => 'nullable|string|max:255|unique:usuarios,telefono,' . $usuario->id,
            'email' => 'required|email|max:255|unique:usuarios,email,' . $usuario->id,
            'biografia' => 'nullable|string',
            'anios_experiencia' => 'nullable|integer|min:0',
            'precio_por_hora' => 'nullable|numeric|min:0',
            'habilidades' => 'nullable|string',
            'enlaces_portafolio' => 'nullable|string',
            'horario_atencion' => 'nullable',
            'ciudad' => 'nullable|string',
            'categoria_servicio' => 'nullable|string',
            'foto_perfil' => 'nullable|file|mimes:jpg,jpeg,png,webp|max:5120',
        ]);

        // Actualizar datos de la tabla 'usuarios'
        $usuario->update([
            'nombre' => $datosValidados['nombre'],
            'apellido' => $datosValidados['apellido'] ?? null,
            'telefono' => $datosValidados['telefono'] ?? null,
            'email' => $datosValidados['email'],
        ]);

        $datosPerfil = [
            'biografia' => $datosValidados['biografia'] ?? null,
            'anios_experiencia' => $datosValidados['anios_experiencia'] ?? 0,
            'precio_por_hora' => $datosValidados['precio_por_hora'] ?? 0.00,
            'habilidades' => $datosValidados['habilidades'] ?? null,
            'enlaces_portafolio' => $datosValidados['enlaces_portafolio'] ?? null,
            'horario_atencion' => $datosValidados['horario_atencion'] ?? null,
            'categoria_servicio' => $datosValidados['categoria_servicio'] ?? $usuario->perfilProveedor?->categoria_servicio,
        ];

        // La ciudad solo cambia si se envía (la zona de trabajo se edita en PUT /proveedor/zona)
        if ($request->has('ciudad')) {
            $datosPerfil['ciudad'] = $datosValidados['ciudad'] ?? null;
        }

        if ($request->hasFile('foto_perfil')) {
            $archivo = $request->file('foto_perfil');
            $nombre = time() . '_' . preg_replace('/\s+/', '_', $archivo->getClientOriginalName());
            $ruta = $archivo->storeAs('fotos_perfil', $nombre, 'public');
            $datosPerfil['foto_perfil'] = '/storage/' . $ruta;
        }

        // Actualizar o crear datos de la tabla 'perfiles_proveedor'
        $perfil = PerfilProveedor::updateOrCreate(
            ['usuario_id' => $usuario->id],
            $datosPerfil
        );

        // Volver a cargar las relaciones del usuario
        $usuario->load(['rol', 'perfilProveedor']);

        return response()->json([
            'mensaje' => 'Perfil de proveedor actualizado correctamente.',
            'usuario' => $usuario
        ]);
    }

    /** El proveedor sube o cambia su foto de perfil. */
    public function guardarFotoPerfil(Request $request)
    {
        return $this->guardarFoto($request, 'foto_perfil', 'fotos_perfil', 'Foto de perfil guardada.');
    }

    /** Quita la foto de perfil: se vuelve a ver la silueta. */
    public function quitarFotoPerfil()
    {
        return $this->cambiarFoto('foto_perfil', fn () => null, 'Foto de perfil eliminada.');
    }

    /** El proveedor sube o cambia la foto de portada de su perfil público. */
    public function guardarPortada(Request $request)
    {
        return $this->guardarFoto($request, 'foto_portada', 'portadas', 'Foto de portada guardada.');
    }

    /** Quita la portada: el perfil vuelve a mostrar el fondo de la marca. */
    public function quitarPortada()
    {
        return $this->cambiarFoto('foto_portada', fn () => null, 'Foto de portada eliminada.');
    }

    private function guardarFoto(Request $request, string $campo, string $carpeta, string $mensaje)
    {
        $request->validate([$campo => 'required|image|mimes:jpg,jpeg,png,webp|max:5120'], [
            'required' => 'Elige una foto.',
            'image' => 'El archivo debe ser una foto.',
            'mimes' => 'Usa una foto JPG, PNG o WEBP.',
            'max' => 'La foto puede pesar máximo 5 MB.',
            'uploaded' => 'No pudimos recibir la foto. Prueba con una más liviana.',
        ]);

        return $this->cambiarFoto($campo, fn () => Imagenes::guardar($request->file($campo), $carpeta), $mensaje);
    }

    /** Guarda la nueva ruta (o null) y borra del disco la foto anterior. */
    private function cambiarFoto(string $campo, \Closure $nueva, string $mensaje)
    {
        $usuario = JWTAuth::user();
        if (!$usuario || $usuario->rol_id !== 2) {
            return response()->json(['mensaje' => 'Solo para proveedores.'], 403);
        }

        $anterior = $usuario->perfilProveedor?->{$campo};
        PerfilProveedor::updateOrCreate(['usuario_id' => $usuario->id], [$campo => $nueva()]);
        Imagenes::borrar($anterior);

        return response()->json(['mensaje' => $mensaje, 'usuario' => $usuario->load(['rol', 'perfilProveedor'])]);
    }

    /**
     * El proveedor actualiza su zona de trabajo: municipio, radio de desplazamiento y barrios.
     * Los clientes la ven en su perfil (mapa con el radio) y las solicitudes indican si quedan dentro o fuera.
     */
    public function actualizarZona(Request $request)
    {
        $usuario = JWTAuth::user();
        if (!$usuario || $usuario->rol_id !== 2) {
            return response()->json(['mensaje' => 'Solo los proveedores tienen zona de trabajo.'], 403);
        }

        $datos = $request->validate([
            'ciudad' => 'required|string|max:255',
            'radio_cobertura_km' => 'required|integer|min:1|max:30',
            'latitud' => 'required|numeric|between:-90,90',
            'longitud' => 'required|numeric|between:-180,180',
            'barrios_cobertura' => 'required|array|min:1|max:30',
            'barrios_cobertura.*' => 'required|string|min:2|max:100',
        ], [
            'ciudad.required' => 'Elige el municipio donde trabajas.',
            'radio_cobertura_km.required' => 'Indica hasta cuántos kilómetros te desplazas.',
            'radio_cobertura_km.min' => 'El radio debe ser de al menos 1 km.',
            'radio_cobertura_km.max' => 'El radio puede ser de máximo 30 km.',
            'latitud.required' => 'Marca en el mapa el punto desde donde atiendes.',
            'longitud.required' => 'Marca en el mapa el punto desde donde atiendes.',
            'barrios_cobertura.required' => 'Elige al menos un barrio donde atiendes.',
            'barrios_cobertura.min' => 'Elige al menos un barrio donde atiendes.',
            'barrios_cobertura.max' => 'Puedes elegir máximo 30 barrios.',
            'barrios_cobertura.*.min' => 'Escribe el nombre completo del barrio.',
            'barrios_cobertura.*.max' => 'El nombre del barrio es muy largo.',
        ]);

        // Sin espacios sobrantes ni barrios repetidos (sin importar mayúsculas)
        $barrios = [];
        foreach ($datos['barrios_cobertura'] as $barrio) {
            $limpio = trim(preg_replace('/\s+/', ' ', $barrio));
            $barrios[mb_strtolower($limpio)] = $limpio;
        }

        PerfilProveedor::updateOrCreate(['usuario_id' => $usuario->id], [
            'ciudad' => trim($datos['ciudad']),
            'radio_cobertura_km' => $datos['radio_cobertura_km'],
            'barrios_cobertura' => array_values($barrios),
            'latitud' => $datos['latitud'],
            'longitud' => $datos['longitud'],
        ]);

        $usuario->load(['rol', 'perfilProveedor']);

        return response()->json([
            'mensaje' => 'Zona de trabajo actualizada.',
            'usuario' => $usuario,
        ]);
    }
}
