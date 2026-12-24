<?php

namespace App\Http\Controllers;

use App\Models\Pago;
use App\Models\Producto;
use App\Models\Servicio;
use App\Models\Suscripcion;
use App\Services\Planes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

class PlanController extends Controller
{
    /** Catálogo público de planes. */
    public function listar()
    {
        return response()->json(collect(config('planes'))
            ->map(fn ($plan, $clave) => ['clave' => $clave, ...$plan, 'precio_anual' => $plan['precio'] * 10])
            ->values());
    }

    public function miPlan()
    {
        $usuario = JWTAuth::user();
        if ($usuario->rol_id !== 2) {
            return response()->json(['mensaje' => 'Los planes son para proveedores.'], 403);
        }

        return response()->json($this->resumen($usuario->id));
    }

    /** Cambia de plan. Demostración: no hay cobro, pero el plan sí queda activo con sus límites. */
    public function cambiar(Request $request)
    {
        $usuario = JWTAuth::user();
        if ($usuario->rol_id !== 2) {
            return response()->json(['mensaje' => 'Los planes son para proveedores.'], 403);
        }
        $datos = $request->validate([
            'plan' => 'required|in:' . implode(',', array_keys(config('planes'))),
            'periodo' => 'nullable|in:mensual,anual',
        ], ['plan.in' => 'Ese plan no existe.']);

        $actual = Planes::suscripcion($usuario->id);
        if ($datos['plan'] === 'base') {
            // Lo ya pagado se respeta hasta que vence
            $actual?->update(['estado' => 'cancelada']);

            return response()->json([
                'mensaje' => $actual
                    ? 'No se renovará. Conservas tu plan hasta el ' . $actual->vence_en->format('d/m/Y') . '.'
                    : 'Ya estás en el plan Base.',
                ...$this->resumen($usuario->id),
            ]);
        }

        $anual = ($datos['periodo'] ?? 'mensual') === 'anual';
        DB::transaction(function () use ($usuario, $datos, $anual) {
            Suscripcion::where('usuario_id', $usuario->id)->whereIn('estado', ['activa', 'cancelada'])->update(['estado' => 'reemplazada']);
            Suscripcion::create([
                'usuario_id' => $usuario->id,
                'plan' => $datos['plan'],
                'periodo' => $anual ? 'anual' : 'mensual',
                'precio' => config("planes.{$datos['plan']}.precio") * ($anual ? 10 : 1),
                'estado' => 'activa',
                'inicia_en' => now(),
                'vence_en' => $anual ? now()->addYear() : now()->addMonth(),
                'es_demo' => true,
            ]);
        });

        return response()->json([
            'mensaje' => 'Ya tienes el plan ' . config("planes.{$datos['plan']}.nombre") . '. Es una demostración: no se hizo ningún cobro.',
            ...$this->resumen($usuario->id),
        ]);
    }

    private function resumen(string $usuarioId): array
    {
        $suscripcion = Planes::suscripcion($usuarioId);
        $plan = Planes::de($usuarioId);
        $credito = 0;
        if ($suscripcion) {
            $total = max(1, $suscripcion->inicia_en->diffInDays($suscripcion->vence_en));
            $quedan = max(0, now()->diffInDays($suscripcion->vence_en));
            $credito = (int) round($suscripcion->precio * min(1, $quedan / $total));
        }

        return [
            'plan' => $plan,
            'suscripcion' => $suscripcion?->only(['periodo', 'precio', 'estado', 'inicia_en', 'vence_en', 'es_demo']),
            'credito' => $credito, // Días ya pagados que se descuentan al cambiar de plan
            'uso' => [
                'servicios' => Servicio::where('usuario_id', $usuarioId)->count(),
                'productos' => Producto::where('usuario_id', $usuarioId)->count(),
            ],
            // Para comparar la comisión de cada plan con las ventas reales del mes
            'ventas_mes' => [
                'servicios' => (int) Pago::where('proveedor_id', $usuarioId)->whereNotNull('solicitud_id')
                    ->where('estado', '!=', 'reembolsado')->where('created_at', '>=', now()->startOfMonth())->sum('monto'),
                'tienda' => (int) Pago::where('proveedor_id', $usuarioId)->whereNotNull('pedido_id')
                    ->where('estado', '!=', 'reembolsado')->where('created_at', '>=', now()->startOfMonth())->sum('monto'),
                'comision' => (int) Pago::where('proveedor_id', $usuarioId)
                    ->where('estado', '!=', 'reembolsado')->where('created_at', '>=', now()->startOfMonth())->sum('comision'),
            ],
        ];
    }
}
