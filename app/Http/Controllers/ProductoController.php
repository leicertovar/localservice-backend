<?php

namespace App\Http\Controllers;

use App\Models\MovimientoInventario;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\ProductoImagen;
use App\Services\AcuerdoJusto;
use App\Services\Planes;
use App\Support\Imagenes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Tienda pública, productos del proveedor e inventario. */
class ProductoController extends Controller
{
    // ---------- Tienda pública ----------

    public function tienda(Request $request)
    {
        $filtros = $request->validate([
            'buscar' => 'nullable|string|max:80',
            'categoria' => 'nullable|string|max:60',
            'proveedor_id' => 'nullable|uuid',
        ]);
        $productos = $this->publicos()
            ->when($filtros['proveedor_id'] ?? null, fn ($q, $id) => $q->where('usuario_id', $id))
            ->when($filtros['categoria'] ?? null, fn ($q, $c) => $q->where('categoria', $c))
            ->when($filtros['buscar'] ?? null, function ($q, $texto) {
                $patron = '%' . mb_strtolower(addcslashes($texto, '%_\\')) . '%';
                $q->where(fn ($q) => $q->whereRaw("lower(nombre) like ? escape '\\'", [$patron])
                    ->orWhereRaw("lower(descripcion) like ? escape '\\'", [$patron]));
            })
            ->latest('id')->limit(200)->get();

        $planes = Planes::claves($productos->pluck('usuario_id')->unique());

        return response()->json($productos
            ->map(fn ($p) => $this->ficha($p, $planes[$p->usuario_id] ?? 'base'))
            // Primero los disponibles; luego, los de planes con prioridad y buena calificación
            ->sortBy(fn ($p) => [$p['agotado'] ? 1 : 0, $p['destacado'] ? 0 : 1])
            ->values());
    }

    public function detalle($id)
    {
        $producto = $this->publicos()->find($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Este producto ya no está disponible.'], 404);
        }

        return response()->json($this->ficha($producto, Planes::clave($producto->usuario_id)));
    }

    private function publicos()
    {
        return Producto::where('esta_activo', true)
            ->whereNotIn('usuario_id', AcuerdoJusto::ocultos())
            ->whereHas('proveedor', fn ($q) => $q->where('esta_aprobado', true)->whereNull('desactivado_en')->whereNull('eliminado_en'))
            ->with(['imagenes:id,producto_id,ruta,orden', 'proveedor:id,nombre,apellido', 'proveedor.perfilProveedor:id,usuario_id,categoria_servicio,foto_perfil,calificacion,total_resenas,esta_verificado,ciudad']);
    }

    private function ficha(Producto $p, string $plan): array
    {
        $perfil = $p->proveedor?->perfilProveedor;

        return [
            'id' => $p->id, 'nombre' => $p->nombre, 'categoria' => $p->categoria, 'descripcion' => $p->descripcion,
            'precio' => $p->precio, 'agotado' => $p->existencias <= 0, 'existencias' => $p->existencias,
            'permite_recoger' => $p->permite_recoger, 'permite_domicilio' => $p->permite_domicilio,
            'imagenes' => $p->imagenes->pluck('ruta'),
            'destacado' => Planes::esDestacado($plan, (float) $perfil?->calificacion),
            'vendedor' => [
                'id' => $p->usuario_id,
                'nombre' => trim("{$p->proveedor?->nombre} {$p->proveedor?->apellido}"),
                'categoria' => $perfil?->categoria_servicio,
                'foto_perfil' => $perfil?->foto_perfil,
                'calificacion' => (float) $perfil?->calificacion,
                'total_resenas' => (int) $perfil?->total_resenas,
                'verificado' => (bool) $perfil?->esta_verificado,
                'ciudad' => $perfil?->ciudad,
            ],
        ];
    }

    // ---------- Productos del proveedor ----------

    public function listar()
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $productos = Producto::where('usuario_id', JWTAuth::user()->id)->with('imagenes:id,producto_id,ruta,orden')->latest('id')->get();
        $vendidos = PedidoItem::whereIn('producto_id', $productos->pluck('id'))
            ->whereHas('pedido', fn ($q) => $q->where('estado', '!=', 'cancelado'))
            ->selectRaw('producto_id, sum(cantidad) as total')->groupBy('producto_id')->pluck('total', 'producto_id');

        return response()->json($productos->each(fn ($p) => $p->setAttribute('vendidos', (int) ($vendidos[$p->id] ?? 0))));
    }

    public function crear(Request $request)
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $usuario = JWTAuth::user();
        $datos = $this->validar($request);
        Planes::exigirCupo($usuario->id, 'max_productos', Producto::where('usuario_id', $usuario->id)->count(), 'productos');

        $producto = DB::transaction(function () use ($usuario, $datos) {
            $unidades = (int) ($datos['existencias'] ?? 0);
            $producto = Producto::create([...$datos, 'usuario_id' => $usuario->id, 'existencias' => 0]);
            if ($unidades > 0) {
                $producto->mover('entrada', $unidades, 'Existencias iniciales');
            }

            return $producto;
        });

        return response()->json(['mensaje' => 'Producto publicado.', 'producto' => $producto->fresh('imagenes')], 201);
    }

    public function actualizar(Request $request, $id)
    {
        $producto = $this->propio($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Producto no encontrado.'], 404);
        }
        // Las existencias solo cambian con movimientos, para que el inventario siempre cuadre
        $producto->update(collect($this->validar($request))->except('existencias')->all());

        return response()->json(['mensaje' => 'Producto actualizado.', 'producto' => $producto->fresh('imagenes')]);
    }

    public function alternar($id)
    {
        $producto = $this->propio($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Producto no encontrado.'], 404);
        }
        $producto->update(['esta_activo' => !$producto->esta_activo]);

        return response()->json(['mensaje' => $producto->esta_activo ? 'Producto publicado.' : 'Producto pausado.', 'producto' => $producto]);
    }

    public function eliminar($id)
    {
        $producto = $this->propio($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Producto no encontrado.'], 404);
        }
        $producto->delete();

        return response()->json(['mensaje' => 'Producto eliminado.']);
    }

    public function subirImagenes(Request $request, $id)
    {
        $producto = $this->propio($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Producto no encontrado.'], 404);
        }
        $cupo = Imagenes::MAXIMO - $producto->imagenes()->count();
        if ($cupo <= 0) {
            return response()->json(['mensaje' => 'Este producto ya tiene ' . Imagenes::MAXIMO . ' fotos. Quita una para subir otra.'], 422);
        }
        $request->validate(['imagenes' => 'required|array|min:1', ...Imagenes::reglas($cupo)],
            ['imagenes.required' => 'Elige al menos una foto.', ...Imagenes::mensajes($cupo)]);
        $orden = (int) $producto->imagenes()->max('orden') + 1;
        foreach ($request->file('imagenes') as $archivo) {
            $producto->imagenes()->create(['ruta' => Imagenes::guardar($archivo, 'productos'), 'orden' => $orden++]);
        }

        return response()->json(['mensaje' => 'Fotos agregadas.', 'producto' => $producto->load('imagenes')], 201);
    }

    public function eliminarImagen($id, $imagenId)
    {
        $producto = $this->propio($id);
        $imagen = $producto ? ProductoImagen::where('producto_id', $producto->id)->find($imagenId) : null;
        if (!$imagen) {
            return response()->json(['mensaje' => 'Foto no encontrada.'], 404);
        }
        Imagenes::borrar($imagen->ruta);
        $imagen->delete();

        return response()->json(['mensaje' => 'Foto eliminada.']);
    }

    // ---------- Inventario ----------

    public function inventario()
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $id = JWTAuth::user()->id;
        Planes::exigir($id, 'inventario', 'El inventario está disponible desde el plan Impulso.');

        $productos = Producto::where('usuario_id', $id)->with('imagenes:id,producto_id,ruta,orden')->orderBy('nombre')->get();
        $desde = now()->subDays(30);
        $vendidos = MovimientoInventario::whereIn('producto_id', $productos->pluck('id'))->where('tipo', 'venta')
            ->where('created_at', '>=', $desde)->selectRaw('producto_id, -sum(cantidad) as total')->groupBy('producto_id')->pluck('total', 'producto_id');

        $lista = $productos->map(function ($p) use ($vendidos) {
            $ritmo = ($vendidos[$p->id] ?? 0) / 30;

            return [
                ...$p->only(['id', 'nombre', 'categoria', 'existencias', 'existencias_minimas', 'costo', 'precio', 'codigo_barras', 'imagenes']),
                'por_agotarse' => $p->existencias <= $p->existencias_minimas,
                'dias_restantes' => $ritmo > 0 ? (int) floor($p->existencias / $ritmo) : null,
            ];
        });

        return response()->json([
            'valor_bodega' => (int) $productos->sum(fn ($p) => $p->existencias * ($p->costo ?? $p->precio)),
            'por_agotarse' => $lista->where('por_agotarse', true)->count(),
            'productos' => $lista,
            'movimientos' => MovimientoInventario::whereIn('producto_id', $productos->pluck('id'))
                ->with('producto:id,nombre')->latest('id')->limit(30)->get(),
        ]);
    }

    /** Entrada (compra) o ajuste manual de existencias. */
    public function moverInventario(Request $request, $id)
    {
        $producto = $this->propio($id);
        if (!$producto) {
            return response()->json(['mensaje' => 'Producto no encontrado.'], 404);
        }
        Planes::exigir($producto->usuario_id, 'inventario', 'El inventario está disponible desde el plan Impulso.');
        $datos = $request->validate([
            'tipo' => 'required|in:entrada,ajuste',
            'cantidad' => 'required|integer|not_in:0|between:-100000,100000',
            'nota' => 'nullable|string|max:200',
        ], ['cantidad.required' => 'Escribe cuántas unidades.', 'cantidad.not_in' => 'Escribe una cantidad distinta de cero.']);
        if ($datos['tipo'] === 'entrada' && $datos['cantidad'] < 0) {
            return response()->json(['mensaje' => 'Una entrada suma unidades. Usa un ajuste para restar.'], 422);
        }

        return DB::transaction(function () use ($producto, $datos) {
            $producto = Producto::lockForUpdate()->find($producto->id);
            if ($producto->existencias + $datos['cantidad'] < 0) {
                return response()->json(['mensaje' => "Solo quedan {$producto->existencias} unidades."], 422);
            }
            $producto->mover($datos['tipo'], $datos['cantidad'], $datos['nota'] ?? null);

            return response()->json(['mensaje' => 'Inventario actualizado.', 'producto' => $producto]);
        });
    }

    private function validar(Request $request): array
    {
        return $request->validate([
            'nombre' => 'required|string|min:3|max:120',
            'categoria' => 'required|string|max:60',
            'descripcion' => 'nullable|string|max:1000',
            'precio' => 'required|integer|between:500,50000000',
            'costo' => 'nullable|integer|between:0,50000000',
            'existencias' => 'nullable|integer|between:0,100000',
            'existencias_minimas' => 'nullable|integer|between:0,100000',
            'codigo_barras' => 'nullable|string|max:60',
            'permite_recoger' => 'boolean',
            'permite_domicilio' => 'boolean',
        ], [
            'nombre.required' => 'Escribe el nombre del producto.',
            'nombre.min' => 'El nombre es muy corto.',
            'categoria.required' => 'Elige una categoría.',
            'precio.required' => 'Escribe el precio de venta.',
            'precio.between' => 'El precio debe estar entre $500 y $50.000.000.',
        ]);
    }

    private function propio($id): ?Producto
    {
        return Producto::where('usuario_id', JWTAuth::user()->id)->find($id);
    }

    private function soloProveedor()
    {
        return JWTAuth::user()->rol_id === 2 ? null : response()->json(['mensaje' => 'Solo los proveedores tienen tienda.'], 403);
    }
}
