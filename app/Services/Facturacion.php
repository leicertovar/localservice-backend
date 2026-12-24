<?php

namespace App\Services;

use App\Models\Factura;
use App\Models\Pago;
use App\Models\Usuario;
use Illuminate\Support\Facades\DB;

/** Recibos y facturas de los proveedores, con consecutivo propio. */
class Facturacion
{
    /** @param array $items [['descripcion', 'tipo', 'cantidad', 'precio', 'producto_id'?], ...] */
    public static function crear(array $datos, array $items): Factura
    {
        return DB::transaction(function () use ($datos, $items) {
            // Bloquea al proveedor para que dos facturas simultáneas no repitan el consecutivo
            Usuario::whereKey($datos['proveedor_id'])->lockForUpdate()->first();
            $subtotal = array_sum(array_map(fn ($i) => $i['cantidad'] * $i['precio'], $items));
            $descuento = min((int) ($datos['descuento'] ?? 0), $subtotal);

            $factura = Factura::create([
                ...$datos,
                'consecutivo' => (int) Factura::where('proveedor_id', $datos['proveedor_id'])->max('consecutivo') + 1,
                'subtotal' => $subtotal,
                'descuento' => $descuento,
                'total' => $subtotal - $descuento,
            ]);
            $factura->items()->createMany($items);

            return $factura->load('items');
        });
    }

    /** Recibo automático de un pago liberado. */
    public static function reciboDePago(Pago $pago): Factura
    {
        $cliente = $pago->cliente;
        $items = $pago->pedido
            ? $pago->pedido->items->map(fn ($i) => [
                'descripcion' => $i->nombre, 'tipo' => 'producto', 'cantidad' => $i->cantidad,
                'precio' => $i->precio, 'producto_id' => $i->producto_id,
            ])->all()
            : [[
                'descripcion' => $pago->solicitud?->servicio?->nombre ?? 'Servicio', 'tipo' => 'servicio',
                'cantidad' => 1, 'precio' => $pago->monto,
            ]];
        if ($pago->pedido?->costo_envio) {
            $items[] = ['descripcion' => 'Envío a domicilio', 'tipo' => 'servicio', 'cantidad' => 1, 'precio' => $pago->pedido->costo_envio];
        }

        return self::crear([
            'proveedor_id' => $pago->proveedor_id,
            'cliente_id' => $pago->cliente_id,
            'pago_id' => $pago->id,
            'tipo' => 'recibo',
            'cliente_nombre' => trim("{$cliente?->nombre} {$cliente?->apellido}") ?: 'Cliente',
            'estado' => 'pagada',
        ], $items);
    }
}
