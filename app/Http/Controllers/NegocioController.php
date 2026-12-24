<?php

namespace App\Http\Controllers;

use App\Models\Factura;
use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\PerfilProveedor;
use App\Models\Producto;
use App\Services\Planes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Resumen de "Mi negocio", clientes frecuentes y preferencias de la app. */
class NegocioController extends Controller
{
    /** Días sin volver para considerar que un cliente se está perdiendo. */
    private const DIAS_AUSENTE = 30;

    public function resumen()
    {
        $id = JWTAuth::user()->id;
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $inicio = now()->startOfMonth();
        $pagos = Pago::where('proveedor_id', $id)->where('estado', 'liberado');
        // Mes anterior hasta el mismo día, para comparar periodos iguales
        $corteAnterior = now()->subMonthNoOverflow();
        $mes = (int) (clone $pagos)->where('liberado_en', '>=', $inicio)->sum('neto_proveedor');
        $anterior = (int) (clone $pagos)->whereBetween('liberado_en', [$corteAnterior->copy()->startOfMonth(), $corteAnterior])->sum('neto_proveedor');

        $lunes = now()->startOfWeek();
        $recientes = (clone $pagos)->where('liberado_en', '>=', $lunes->copy()->subWeeks(3))->get(['liberado_en', 'neto_proveedor', 'pedido_id']);
        $semanas = collect(range(3, 0))->map(function ($atras) use ($recientes, $lunes) {
            $desde = $lunes->copy()->subWeeks($atras);
            $grupo = $recientes->filter(fn ($p) => $p->liberado_en->gte($desde) && $p->liberado_en->lt($desde->copy()->addWeek()));

            return [
                'desde' => $desde->toDateString(),
                'servicios' => (int) $grupo->whereNull('pedido_id')->sum('neto_proveedor'),
                'productos' => (int) $grupo->whereNotNull('pedido_id')->sum('neto_proveedor'),
            ];
        });

        return response()->json([
            'plan' => Planes::de($id),
            'recibido_mes' => $mes,
            'recibido_mes_anterior' => $anterior,
            'por_recibir' => (int) Pago::where('proveedor_id', $id)->where('estado', 'retenido')->sum('neto_proveedor'),
            'semanas' => $semanas,
            'productos' => Producto::where('usuario_id', $id)->count(),
            'por_agotarse' => Producto::where('usuario_id', $id)->whereColumn('existencias', '<=', 'existencias_minimas')->count(),
            'pedidos_abiertos' => Pedido::where('proveedor_id', $id)->whereIn('estado', ['pagado', 'preparado', 'en_camino'])->count(),
            'facturas_mes' => Factura::where('proveedor_id', $id)->where('created_at', '>=', $inicio)->count(),
            'clientes' => Pago::where('proveedor_id', $id)->where('estado', '!=', 'reembolsado')->distinct()->count('cliente_id'),
        ]);
    }

    public function clientes()
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $id = JWTAuth::user()->id;
        Planes::exigir($id, 'clientes', 'Ver y recuperar a tus clientes está disponible desde el plan Negocio.');
        $clientes = $this->consultaClientes($id)->get()->map(fn ($c) => [
            'id' => $c->id,
            'nombre' => trim("{$c->nombre} {$c->apellido}"),
            'visitas' => (int) $c->visitas,
            'total' => (int) $c->total,
            'ultima' => $c->ultima,
            'ausente' => now()->subDays(self::DIAS_AUSENTE)->gt($c->ultima),
        ]);

        return response()->json(['ausentes' => $clientes->where('ausente', true)->count(), 'clientes' => $clientes]);
    }

    /** Recordatorio dentro de la app a quienes no vuelven hace un mes (máximo uno por semana a cada persona). */
    public function recordar()
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $usuario = JWTAuth::user();
        Planes::exigir($usuario->id, 'clientes', 'Ver y recuperar a tus clientes está disponible desde el plan Negocio.');
        $enlace = "proveedor:{$usuario->id}";
        $ausentes = $this->consultaClientes($usuario->id)->get()->filter(fn ($c) => now()->subDays(self::DIAS_AUSENTE)->gt($c->ultima))->pluck('id');
        $avisados = Notificacion::whereIn('usuario_id', $ausentes)->where('enlace', $enlace)->where('created_at', '>=', now()->subWeek())->pluck('usuario_id');
        $destinos = $ausentes->diff($avisados);
        foreach ($destinos as $clienteId) {
            Notificacion::crear($clienteId, 'sistema', "{$usuario->nombre} te espera de vuelta", 'Hace un tiempo no agendas. Pide tu próxima cita en un minuto.', $enlace);
        }

        return response()->json([
            'mensaje' => $destinos->isEmpty() ? 'Ya les escribiste esta semana.' : "Recordatorio enviado a {$destinos->count()} cliente(s).",
            'enviados' => $destinos->count(),
        ]);
    }

    /** Barra inferior de la app: el proveedor elige entre Negocio (tienda) y Mapa. */
    public function preferencias(Request $request)
    {
        if ($error = $this->soloProveedor()) {
            return $error;
        }
        $datos = $request->validate(['pestana_inferior' => 'required|in:negocio,mapa'], ['pestana_inferior.in' => 'Elige Negocio o Mapa.']);
        PerfilProveedor::updateOrCreate(['usuario_id' => JWTAuth::user()->id], $datos);

        return response()->json(['mensaje' => 'Barra inferior actualizada.', ...$datos]);
    }

    private function consultaClientes(string $proveedorId)
    {
        return DB::table('pagos')->join('usuarios', 'usuarios.id', '=', 'pagos.cliente_id')
            ->where('pagos.proveedor_id', $proveedorId)->where('pagos.estado', '!=', 'reembolsado')
            ->whereNull('usuarios.eliminado_en')
            ->groupBy('usuarios.id', 'usuarios.nombre', 'usuarios.apellido')
            ->selectRaw('usuarios.id, usuarios.nombre, usuarios.apellido, count(*) as visitas, sum(pagos.monto) as total, max(pagos.created_at) as ultima')
            ->orderByDesc('total');
    }

    private function soloProveedor()
    {
        return JWTAuth::user()->rol_id === 2 ? null : response()->json(['mensaje' => 'Esta sección es para proveedores.'], 403);
    }
}
