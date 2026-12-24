<?php

namespace App\Services;

use App\Models\Pago;
use App\Models\Suscripcion;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Plan vigente de cada proveedor y lo que incluye (ver config/planes.php).
 */
class Planes
{
    /** Calificación mínima para aparecer como "Destacado", sin importar el plan. */
    public const CALIFICACION_DESTACADO = 4.3;

    public static function suscripcion(string $usuarioId): ?Suscripcion
    {
        return Suscripcion::where('usuario_id', $usuarioId)
            ->whereIn('estado', ['activa', 'cancelada']) // Cancelada: sigue vigente hasta que vence
            ->where('vence_en', '>', now())
            ->latest('id')
            ->first();
    }

    /** Clave del plan vigente: base, impulso, negocio o equipo. */
    public static function clave(string $usuarioId): string
    {
        return self::suscripcion($usuarioId)?->plan ?? 'base';
    }

    /** Planes de varios proveedores en una sola consulta: ['uuid' => 'impulso']. Los que faltan son Base. */
    public static function claves(iterable $usuarioIds): Collection
    {
        return Suscripcion::whereIn('usuario_id', $usuarioIds)
            ->whereIn('estado', ['activa', 'cancelada'])
            ->where('vence_en', '>', now())
            ->orderBy('id')
            ->pluck('plan', 'usuario_id');
    }

    public static function de(string $usuarioId): array
    {
        $clave = self::clave($usuarioId);

        return ['clave' => $clave, ...config("planes.{$clave}")];
    }

    /** Detiene la acción con un mensaje claro si el plan no incluye esa función. */
    public static function exigir(string $usuarioId, string $funcion, string $mensaje): void
    {
        if (!self::de($usuarioId)[$funcion]) {
            throw ValidationException::withMessages(['plan' => $mensaje]);
        }
    }

    /** Detiene la creación si ya se alcanzó el máximo del plan. */
    public static function exigirCupo(string $usuarioId, string $limite, int $actuales, string $cosa): void
    {
        $plan = self::de($usuarioId);
        if ($plan[$limite] !== null && $actuales >= $plan[$limite]) {
            throw ValidationException::withMessages([
                'plan' => "Tu plan {$plan['nombre']} permite {$plan[$limite]} {$cosa}. Mejora tu plan para agregar más.",
            ]);
        }
    }

    /** Porcentaje de comisión de un servicio: baja cada vez que el mismo cliente vuelve. */
    public static function comisionServicio(string $proveedorId, string $clienteId): float
    {
        $escala = self::de($proveedorId)['comision_servicio'];
        $anteriores = Pago::where('proveedor_id', $proveedorId)
            ->where('cliente_id', $clienteId)
            ->whereNotNull('solicitud_id')
            ->where('estado', '!=', 'reembolsado')
            ->count();

        return (float) $escala[min($anteriores, count($escala) - 1)];
    }

    public static function comisionTienda(string $proveedorId): float
    {
        return (float) self::de($proveedorId)['comision_tienda'];
    }

    /** ¿Aparece como "Destacado"? Plan pago y buena calificación. */
    public static function esDestacado(string $clave, ?float $calificacion): bool
    {
        return config("planes.{$clave}.prioridad", 0) > 0 && (float) $calificacion >= self::CALIFICACION_DESTACADO;
    }
}
