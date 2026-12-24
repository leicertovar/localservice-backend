<?php

namespace App\Http\Controllers;

use App\Models\Factura;
use App\Models\Notificacion;
use App\Models\Producto;
use App\Services\Facturacion;
use App\Services\PagosProtegidos;
use App\Services\Planes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tymon\JWTAuth\Facades\JWTAuth;

class FacturaController extends Controller
{
    /** Facturas emitidas (proveedor) o recibidas (cliente). */
    public function listar()
    {
        $usuario = JWTAuth::user();
        $esProveedor = $usuario->rol_id === 2;
        $facturas = Factura::where($esProveedor ? 'proveedor_id' : 'cliente_id', $usuario->id)
            ->with(['items', 'proveedor:id,nombre,apellido'])->latest('id')->limit(300)->get();
        $mes = $facturas->filter(fn ($f) => $f->estado !== 'anulada' && $f->created_at->gte(now()->startOfMonth()));

        return response()->json([
            'facturado_mes' => (int) $mes->sum('total'),
            'sin_pagar' => (int) $facturas->where('estado', 'pendiente')->sum('total'),
            'facturas' => $facturas,
        ]);
    }

    public function detalle($id)
    {
        $factura = $this->buscar($id);

        return $factura
            ? response()->json($factura->load(['items', 'proveedor:id,nombre,apellido', 'proveedor.perfilProveedor:id,usuario_id,categoria_servicio,ciudad,foto_perfil']))
            : response()->json(['mensaje' => 'Factura no encontrada.'], 404);
    }

    /** Factura manual. Los productos incluidos salen del inventario. */
    public function crear(Request $request)
    {
        $usuario = JWTAuth::user();
        if ($usuario->rol_id !== 2) {
            return response()->json(['mensaje' => 'Solo los proveedores crean facturas.'], 403);
        }
        Planes::exigir($usuario->id, 'recibos', 'Crear facturas está disponible desde el plan Impulso.');
        $datos = $request->validate([
            'cliente_nombre' => 'required|string|min:3|max:150',
            'cliente_documento' => 'nullable|string|max:30',
            'cliente_correo' => 'nullable|email|max:150',
            'tipo' => 'nullable|in:recibo,electronica',
            'descuento' => 'nullable|integer|min:0',
            'vence_en' => 'nullable|date',
            'nota' => 'nullable|string|max:300',
            'pagada' => 'boolean',
            'items' => 'required|array|min:1|max:50',
            'items.*.descripcion' => 'required|string|max:150',
            'items.*.producto_id' => 'nullable|integer|distinct',
            'items.*.cantidad' => 'required|integer|between:1,9999',
            'items.*.precio' => 'required|integer|between:0,50000000',
        ], [
            'cliente_nombre.required' => 'Escribe a nombre de quién va la factura.',
            'items.required' => 'Agrega al menos un servicio o producto.',
        ]);
        if (($datos['tipo'] ?? 'recibo') === 'electronica') {
            Planes::exigir($usuario->id, 'factura_electronica', 'La factura electrónica está disponible desde el plan Negocio.');
        }

        $factura = DB::transaction(function () use ($usuario, $datos) {
            $items = [];
            $porDescontar = [];
            foreach (collect($datos['items'])->sortBy('producto_id') as $item) {
                if (!empty($item['producto_id'])) {
                    $producto = Producto::where('usuario_id', $usuario->id)->lockForUpdate()->find($item['producto_id']);
                    if (!$producto || $producto->existencias < $item['cantidad']) {
                        throw ValidationException::withMessages(['items' => $producto
                            ? "Solo quedan {$producto->existencias} unidades de {$producto->nombre}."
                            : 'Uno de los productos ya no existe.']);
                    }
                    $porDescontar[] = [$producto, $item['cantidad']];
                }
                $items[] = [
                    'descripcion' => $item['descripcion'], 'producto_id' => $item['producto_id'] ?? null,
                    'tipo' => empty($item['producto_id']) ? 'servicio' : 'producto',
                    'cantidad' => $item['cantidad'], 'precio' => $item['precio'],
                ];
            }
            $factura = Facturacion::crear([
                'proveedor_id' => $usuario->id,
                'tipo' => $datos['tipo'] ?? 'recibo',
                'cliente_nombre' => $datos['cliente_nombre'],
                'cliente_documento' => $datos['cliente_documento'] ?? null,
                'cliente_correo' => $datos['cliente_correo'] ?? null,
                'descuento' => $datos['descuento'] ?? 0,
                'estado' => ($datos['pagada'] ?? false) ? 'pagada' : 'pendiente',
                'vence_en' => $datos['vence_en'] ?? null,
                'nota' => $datos['nota'] ?? null,
            ], $items);
            foreach ($porDescontar as [$producto, $cantidad]) {
                $producto->mover('venta', -$cantidad, "Factura {$factura->consecutivo}");
            }

            return $factura;
        });

        return response()->json([
            'mensaje' => "Factura {$factura->consecutivo} creada."
                . ($factura->tipo === 'electronica' ? ' Es una demostración: no se envió a la DIAN.' : ''),
            'factura' => $factura,
        ], 201);
    }

    public function cambiarEstado(Request $request, $id)
    {
        $factura = $this->buscar($id);
        if (!$factura || $factura->proveedor_id !== JWTAuth::user()->id) {
            return response()->json(['mensaje' => 'Factura no encontrada.'], 404);
        }
        $estado = $request->validate(['estado' => 'required|in:pagada,anulada'])['estado'];
        if ($factura->pago_id) {
            return response()->json(['mensaje' => 'Este recibo viene de un pago en la app y no se puede cambiar.'], 422);
        }
        if ($factura->estado === 'anulada' || $factura->estado === $estado) {
            return response()->json(['mensaje' => "La factura ya está {$factura->estado}."], 409);
        }
        DB::transaction(function () use ($factura, $estado) {
            $factura->update(['estado' => $estado]);
            if ($estado === 'anulada') {
                foreach ($factura->items()->whereNotNull('producto_id')->orderBy('producto_id')->get() as $item) {
                    Producto::withTrashed()->lockForUpdate()->find($item->producto_id)?->mover('devolucion', $item->cantidad, "Factura {$factura->consecutivo} anulada");
                }
            }
        });
        if ($factura->cliente_id) {
            Notificacion::crear($factura->cliente_id, 'pago', 'Tu factura cambió', "La factura {$factura->consecutivo} por " . PagosProtegidos::pesos($factura->total) . " quedó {$estado}.");
        }

        return response()->json(['mensaje' => "Factura {$estado}.", 'factura' => $factura->load('items')]);
    }

    private function buscar($id): ?Factura
    {
        $usuarioId = JWTAuth::user()->id;

        return Factura::where(fn ($q) => $q->where('proveedor_id', $usuarioId)->orWhere('cliente_id', $usuarioId))->find($id);
    }
}
