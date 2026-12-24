<?php

namespace App\Services;

use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\SolicitudServicio;
use Illuminate\Support\Facades\DB;

/**
 * Pago protegido, en modo demostración: no se cobra dinero real ni se piden datos de la tarjeta o la cuenta.
 * El registro sí es completo (retención, comisión, código de cierre, liberación y reembolso) para poder
 * conectar una pasarela más adelante sin cambiar el resto del sistema.
 */
class PagosProtegidos
{
    public const METODOS = ['pse', 'nequi', 'tarjeta'];
    private const MAX_INTENTOS_CODIGO = 5;
    /** Cada cuántos servicios con el mismo proveedor el cliente recibe de regalo el valor de uno. */
    public const SERVICIOS_PARA_REGALO = 10;
    private const REGALO_MAXIMO = 50000;

    public static function retenerSolicitud(SolicitudServicio $solicitud, string $metodo, bool $usarPuntos): Pago
    {
        $monto = (int) $solicitud->monto_cotizado;

        return self::crear([
            'cliente_id' => $solicitud->cliente_id,
            'proveedor_id' => $solicitud->proveedor_id,
            'solicitud_id' => $solicitud->id,
            'metodo' => $metodo,
        ], $monto, Planes::comisionServicio($solicitud->proveedor_id, $solicitud->cliente_id),
            $usarPuntos ? Puntos::descuentoPara($solicitud->cliente_id, $monto) : 0);
    }

    public static function retenerPedido(Pedido $pedido, string $metodo): Pago
    {
        return self::crear([
            'cliente_id' => $pedido->cliente_id,
            'proveedor_id' => $pedido->proveedor_id,
            'pedido_id' => $pedido->id,
            'metodo' => $metodo,
        ], $pedido->subtotal + $pedido->costo_envio, Planes::comisionTienda($pedido->proveedor_id), (int) $pedido->descuento_puntos);
    }

    /** El descuento por puntos lo asume la plataforma: el proveedor recibe sobre el valor completo. */
    private static function crear(array $datos, int $monto, float $porcentaje, int $descuento): Pago
    {
        $comision = (int) round($monto * $porcentaje / 100);
        $pago = Pago::create([
            ...$datos,
            'monto' => $monto,
            'descuento_puntos' => $descuento,
            'porcentaje_comision' => $porcentaje,
            'comision' => $comision,
            'neto_proveedor' => $monto - $comision,
            'estado' => 'retenido',
            'codigo_cierre' => str_pad((string) random_int(0, 9999), 4, '0', STR_PAD_LEFT),
            'es_demo' => true,
        ]);
        Puntos::mover($pago->cliente_id, -intdiv($descuento, Puntos::VALOR_PUNTO), 'Usados en un pago', $pago->id);

        return $pago->refresh();
    }

    /** Entrega el dinero al proveedor. Llamarla dos veces no tiene efecto. */
    public static function liberar(?Pago $pago): bool
    {
        return $pago && DB::transaction(function () use ($pago) {
            $pago = Pago::lockForUpdate()->find($pago->id);
            if ($pago?->estado !== 'retenido') {
                return false;
            }
            $pago->update(['estado' => 'liberado', 'liberado_en' => now()]);

            $pagado = $pago->monto - $pago->descuento_puntos;
            Puntos::mover($pago->cliente_id, intdiv($pagado, Puntos::PESOS_POR_PUNTO_GANADO), 'Ganados por tu pago', $pago->id);
            self::regalarSiCorresponde($pago);
            Facturacion::reciboDePago($pago);

            Notificacion::crear(
                $pago->proveedor_id,
                'pago',
                'Pago liberado',
                'Recibes ' . self::pesos($pago->neto_proveedor) . " (comisión del {$pago->porcentaje_comision}%). Es un pago de demostración.",
                self::enlace($pago)
            );

            return true;
        });
    }

    /** Devuelve el dinero al cliente (cancelación o disputa resuelta a su favor). */
    public static function reembolsar(?Pago $pago): bool
    {
        return $pago && DB::transaction(function () use ($pago) {
            $pago = Pago::lockForUpdate()->find($pago->id);
            if ($pago?->estado !== 'retenido') {
                return false;
            }
            $pago->update(['estado' => 'reembolsado', 'reembolsado_en' => now()]);
            Puntos::mover($pago->cliente_id, intdiv($pago->descuento_puntos, Puntos::VALOR_PUNTO), 'Devueltos por un reembolso', $pago->id);
            Notificacion::crear(
                $pago->cliente_id,
                'pago',
                'Te devolvimos el dinero',
                'Reembolsamos ' . self::pesos($pago->monto - $pago->descuento_puntos) . '. Es un pago de demostración.',
                self::enlace($pago)
            );

            return true;
        });
    }

    /** null si el código es correcto; si no, el motivo para mostrarle al proveedor. */
    public static function revisarCodigo(Pago $pago, string $codigo): ?string
    {
        if ($pago->intentos_codigo >= self::MAX_INTENTOS_CODIGO) {
            return 'Se acabaron los intentos. Pídele al cliente que confirme desde su app.';
        }
        if (!hash_equals($pago->codigo_cierre, $codigo)) {
            $pago->increment('intentos_codigo');
            $quedan = self::MAX_INTENTOS_CODIGO - $pago->intentos_codigo;

            return $quedan > 0
                ? "El código no coincide. Te quedan {$quedan} " . ($quedan === 1 ? 'intento.' : 'intentos.')
                : 'Se acabaron los intentos. Pídele al cliente que confirme desde su app.';
        }

        return null;
    }

    private static function regalarSiCorresponde(Pago $pago): void
    {
        if (!$pago->solicitud_id) {
            return;
        }
        $servicios = Pago::where('cliente_id', $pago->cliente_id)->where('proveedor_id', $pago->proveedor_id)
            ->whereNotNull('solicitud_id')->where('estado', 'liberado')->count();
        if ($servicios > 0 && $servicios % self::SERVICIOS_PARA_REGALO === 0) {
            $regalo = min($pago->monto, self::REGALO_MAXIMO);
            Puntos::mover($pago->cliente_id, intdiv($regalo, Puntos::VALOR_PUNTO), "Regalo por {$servicios} servicios con el mismo proveedor", $pago->id);
            Notificacion::crear($pago->cliente_id, 'pago', 'Tienes un regalo',
                "Completaste {$servicios} servicios con el mismo proveedor: te dimos " . self::pesos($regalo) . ' en puntos.', self::enlace($pago));
        }
    }

    public static function enlace(Pago $pago): string
    {
        return $pago->pedido_id ? "pedido:{$pago->pedido_id}" : "solicitud:{$pago->solicitud_id}";
    }

    public static function pesos(int $valor): string
    {
        return '$' . number_format($valor, 0, ',', '.');
    }
}
