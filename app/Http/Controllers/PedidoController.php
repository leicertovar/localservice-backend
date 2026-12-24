<?php

namespace App\Http\Controllers;

use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Services\AcuerdoJusto;
use App\Services\PagosProtegidos;
use App\Services\Puntos;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tymon\JWTAuth\Facades\JWTAuth;

class PedidoController extends Controller
{
    public const COSTO_ENVIO = 5000;

    private const RELACIONES = [
        'items', 'items.producto:id,deleted_at', 'items.producto.imagenes:id,producto_id,ruta,orden', 'cliente:id,nombre,apellido',
        'proveedor:id,nombre,apellido', 'proveedor.perfilProveedor:id,usuario_id,categoria_servicio,foto_perfil,ciudad', 'pago',
    ];

    /** Compra de un solo vendedor: descuenta inventario y deja el pago retenido (demostración). */
    public function crear(Request $request)
    {
        $cliente = JWTAuth::user();
        if ($cliente->rol_id !== 1) {
            return response()->json(['mensaje' => 'Solo los clientes pueden comprar en la tienda.'], 403);
        }
        $datos = $request->validate([
            'items' => 'required|array|min:1|max:30',
            'items.*.producto_id' => 'required|integer|distinct',
            'items.*.cantidad' => 'required|integer|between:1,99',
            'entrega' => 'required|in:recoger,domicilio',
            'direccion' => 'required_if:entrega,domicilio|nullable|string|min:5|max:255',
            'telefono' => 'nullable|string|min:7|max:30',
            'metodo_pago' => 'required|in:' . implode(',', PagosProtegidos::METODOS),
            'usar_puntos' => 'boolean',
        ], [
            'items.required' => 'Tu carrito está vacío.',
            'direccion.required_if' => 'Escribe la dirección de entrega.',
            'direccion.min' => 'Escribe la dirección completa.',
            'metodo_pago.required' => 'Elige cómo quieres pagar.',
        ]);

        $pedido = DB::transaction(function () use ($cliente, $datos) {
            $cantidades = collect($datos['items'])->pluck('cantidad', 'producto_id');
            // Siempre en el mismo orden, para que dos compras simultáneas no se bloqueen entre sí
            $productos = Producto::whereIn('id', $cantidades->keys())->where('esta_activo', true)->orderBy('id')->lockForUpdate()->get();

            if ($productos->count() !== $cantidades->count()) {
                throw ValidationException::withMessages(['items' => 'Un producto de tu carrito ya no está disponible.']);
            }
            if ($productos->pluck('usuario_id')->unique()->count() !== 1) {
                throw ValidationException::withMessages(['items' => 'Haz un pedido por cada vendedor.']);
            }
            $proveedor = $productos->first()->proveedor;
            if (!$proveedor?->esta_aprobado || $proveedor->desactivado_en || $proveedor->eliminado_en || AcuerdoJusto::suspendido($proveedor->id)) {
                throw ValidationException::withMessages(['items' => 'Este vendedor no está disponible en este momento.']);
            }
            $campo = $datos['entrega'] === 'recoger' ? 'permite_recoger' : 'permite_domicilio';
            foreach ($productos as $p) {
                if ($p->existencias < $cantidades[$p->id]) {
                    throw ValidationException::withMessages(['items' => $p->existencias > 0
                        ? "Solo quedan {$p->existencias} unidades de {$p->nombre}."
                        : "{$p->nombre} está agotado."]);
                }
                if (!$p->{$campo}) {
                    throw ValidationException::withMessages(['entrega' => "{$p->nombre} no se puede "
                        . ($datos['entrega'] === 'recoger' ? 'recoger.' : 'enviar a domicilio.')]);
                }
            }

            $subtotal = (int) $productos->sum(fn ($p) => $p->precio * $cantidades[$p->id]);
            $envio = $datos['entrega'] === 'domicilio' ? self::COSTO_ENVIO : 0;
            $descuento = ($datos['usar_puntos'] ?? false) ? Puntos::descuentoPara($cliente->id, $subtotal) : 0;
            $pedido = Pedido::create([
                'cliente_id' => $cliente->id, 'proveedor_id' => $proveedor->id, 'estado' => 'pagado',
                'entrega' => $datos['entrega'], 'direccion' => $envio ? $datos['direccion'] : null,
                'telefono' => $datos['telefono'] ?? $cliente->telefono,
                'subtotal' => $subtotal, 'costo_envio' => $envio, 'descuento_puntos' => $descuento,
                'total' => $subtotal + $envio - $descuento,
            ]);
            foreach ($productos as $p) {
                $pedido->items()->create(['producto_id' => $p->id, 'nombre' => $p->nombre, 'precio' => $p->precio, 'cantidad' => $cantidades[$p->id]]);
                $p->mover('venta', -$cantidades[$p->id], "Pedido {$pedido->id}");
                if ($p->existencias <= $p->existencias_minimas) {
                    Notificacion::crear($proveedor->id, 'sistema', $p->existencias ? 'Un producto está por agotarse' : 'Se agotó un producto',
                        $p->existencias ? "Quedan {$p->existencias} unidades de {$p->nombre}." : "Ya no quedan unidades de {$p->nombre}.", 'inventario');
                }
            }
            PagosProtegidos::retenerPedido($pedido, $datos['metodo_pago']);
            Notificacion::crear($proveedor->id, 'pago', 'Nuevo pedido',
                "{$cliente->nombre} compró " . $pedido->items()->sum('cantidad') . ' producto(s) por ' . PagosProtegidos::pesos($subtotal) . '.', "pedido:{$pedido->id}");

            return $pedido;
        });

        return response()->json([
            'mensaje' => 'Pedido confirmado. Es una demostración: no se hizo ningún cobro.',
            'pedido' => $this->presentar($pedido->fresh(self::RELACIONES)),
        ], 201);
    }

    /** Pedidos del usuario: los que compró (cliente) o los que recibió (proveedor). */
    public function listar()
    {
        $usuario = JWTAuth::user();

        return response()->json(Pedido::where($usuario->rol_id === 2 ? 'proveedor_id' : 'cliente_id', $usuario->id)
            ->with(self::RELACIONES)->latest('id')->limit(200)->get()->map(fn ($p) => $this->presentar($p)));
    }

    public function detalle($id)
    {
        $pedido = $this->buscar($id);

        return $pedido
            ? response()->json($this->presentar($pedido->load(self::RELACIONES)))
            : response()->json(['mensaje' => 'Pedido no encontrado.'], 404);
    }

    /** El vendedor avanza el pedido: pagado → preparado → en camino (solo domicilio). */
    public function avanzar($id)
    {
        $pedido = $this->buscar($id);
        if (!$pedido || $pedido->proveedor_id !== JWTAuth::user()->id) {
            return response()->json(['mensaje' => 'Pedido no encontrado.'], 404);
        }
        $siguiente = match (true) {
            $pedido->estado === 'pagado' => 'preparado',
            $pedido->estado === 'preparado' && $pedido->entrega === 'domicilio' => 'en_camino',
            default => null,
        };
        if (!$siguiente) {
            return response()->json(['mensaje' => 'El cliente debe confirmar que lo recibió.', 'estado' => $pedido->estado], 409);
        }
        $pedido->update(['estado' => $siguiente, $siguiente === 'preparado' ? 'preparado_en' : 'enviado_en' => now()]);
        Notificacion::crear($pedido->cliente_id, 'pago', $siguiente === 'en_camino' ? 'Tu pedido va en camino' : 'Tu pedido está listo',
            $siguiente === 'en_camino' ? 'Confirma en la app cuando lo recibas.'
                : ($pedido->entrega === 'recoger' ? 'Ya puedes pasar a recogerlo.' : 'Saldrá pronto a tu dirección.'), "pedido:{$pedido->id}");

        return response()->json(['mensaje' => 'Pedido actualizado.', 'pedido' => $this->presentar($pedido->fresh(self::RELACIONES))]);
    }

    /** El cliente confirma que lo recibió, o el vendedor escribe el código de cierre: se libera el pago. */
    public function entregar(Request $request, $id)
    {
        $pedido = $this->buscar($id);
        if (!$pedido) {
            return response()->json(['mensaje' => 'Pedido no encontrado.'], 404);
        }
        if (in_array($pedido->estado, ['entregado', 'cancelado'], true)) {
            return response()->json(['mensaje' => "El pedido ya está {$pedido->estado}.", 'estado' => $pedido->estado], 409);
        }
        if ($pedido->proveedor_id === JWTAuth::user()->id) {
            $codigo = $request->validate(['codigo' => 'required|digits:4'], [
                'codigo.required' => 'Pídele al cliente su código de 4 dígitos.', 'codigo.digits' => 'El código tiene 4 dígitos.',
            ])['codigo'];
            if ($error = PagosProtegidos::revisarCodigo($pedido->pago, $codigo)) {
                return response()->json(['mensaje' => $error, 'errors' => ['codigo' => [$error]]], 422);
            }
        }
        DB::transaction(function () use ($pedido) {
            $pedido->update(['estado' => 'entregado', 'entregado_en' => now()]);
            PagosProtegidos::liberar($pedido->pago);
        });

        return response()->json(['mensaje' => 'Pedido entregado.', 'pedido' => $this->presentar($pedido->fresh(self::RELACIONES))]);
    }

    /** Se puede cancelar hasta que sale a domicilio: las unidades vuelven al inventario y se reembolsa. */
    public function cancelar($id)
    {
        $pedido = $this->buscar($id);
        if (!$pedido) {
            return response()->json(['mensaje' => 'Pedido no encontrado.'], 404);
        }

        return DB::transaction(function () use ($pedido) {
            $pedido = Pedido::lockForUpdate()->find($pedido->id);
            if (!in_array($pedido->estado, ['pagado', 'preparado'], true)) {
                return response()->json(['mensaje' => 'Este pedido ya no se puede cancelar.', 'estado' => $pedido->estado], 409);
            }
            $pedido->update(['estado' => 'cancelado', 'cancelado_en' => now()]);
            foreach ($pedido->items()->orderBy('producto_id')->get() as $item) {
                Producto::withTrashed()->lockForUpdate()->find($item->producto_id)?->mover('devolucion', $item->cantidad, "Pedido {$pedido->id} cancelado");
            }
            PagosProtegidos::reembolsar(Pago::where('pedido_id', $pedido->id)->first());
            $usuario = JWTAuth::user();
            Notificacion::crear($usuario->id === $pedido->cliente_id ? $pedido->proveedor_id : $pedido->cliente_id, 'pago', 'Pedido cancelado',
                "{$usuario->nombre} canceló el pedido {$pedido->id}.", "pedido:{$pedido->id}");

            return response()->json(['mensaje' => 'Pedido cancelado.', 'pedido' => $this->presentar($pedido->fresh(self::RELACIONES))]);
        });
    }

    private function buscar($id): ?Pedido
    {
        $usuarioId = JWTAuth::user()->id;

        return Pedido::where(fn ($q) => $q->where('cliente_id', $usuarioId)->orWhere('proveedor_id', $usuarioId))->find($id);
    }

    /** El código de cierre solo lo ve quien compró. */
    private function presentar(Pedido $pedido): Pedido
    {
        if ($pedido->pago && $pedido->cliente_id === JWTAuth::user()->id) {
            $pedido->pago->makeVisible('codigo_cierre');
        }

        return $pedido;
    }
}
