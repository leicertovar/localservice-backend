<?php

namespace App\Services;

use App\Models\MovimientoPuntos;

/** Puntos del cliente: gana 1 por cada $1.000 pagados y cada punto vale $10. */
class Puntos
{
    public const PESOS_POR_PUNTO_GANADO = 1000;
    public const VALOR_PUNTO = 10;

    public static function saldo(string $usuarioId): int
    {
        return max(0, (int) MovimientoPuntos::where('usuario_id', $usuarioId)->sum('puntos'));
    }

    /** Descuento en pesos que puede usar en una compra (nunca más de la mitad del valor). */
    public static function descuentoPara(string $usuarioId, int $monto): int
    {
        $maximo = intdiv(intdiv($monto, 2), self::VALOR_PUNTO) * self::VALOR_PUNTO;

        return min(self::saldo($usuarioId) * self::VALOR_PUNTO, $maximo);
    }

    public static function mover(string $usuarioId, int $puntos, string $motivo, ?int $pagoId = null): void
    {
        if ($puntos !== 0) {
            MovimientoPuntos::create(['usuario_id' => $usuarioId, 'puntos' => $puntos, 'motivo' => $motivo, 'pago_id' => $pagoId]);
        }
    }
}
