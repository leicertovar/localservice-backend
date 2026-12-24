<?php

namespace App\Http\Controllers;

use App\Models\CitaRecurrente;
use App\Models\Pago;
use App\Models\SolicitudServicio;
use App\Services\PagosProtegidos;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Tymon\JWTAuth\Facades\JWTAuth;

/** "Lo que repites": citas que se preparan solas cada cierto tiempo. */
class CitaRecurrenteController extends Controller
{
    public function listar()
    {
        $usuario = JWTAuth::user();
        $citas = CitaRecurrente::where($usuario->rol_id === 2 ? 'proveedor_id' : 'cliente_id', $usuario->id)
            ->with(['proveedor:id,nombre,apellido', 'proveedor.perfilProveedor:id,usuario_id,categoria_servicio,foto_perfil', 'cliente:id,nombre,apellido',
                'servicio:id,nombre,precio', 'origen:id,hora,monto_cotizado'])
            ->orderBy('proxima_fecha')->get();
        $hechos = Pago::where('cliente_id', $usuario->id)->whereNotNull('solicitud_id')->where('estado', 'liberado')
            ->selectRaw('proveedor_id, count(*) as total')->groupBy('proveedor_id')->pluck('total', 'proveedor_id');

        return response()->json([
            'servicios_para_regalo' => PagosProtegidos::SERVICIOS_PARA_REGALO,
            'citas' => $citas->each(fn ($c) => $c->setAttribute('servicios_hechos', (int) ($hechos[$c->proveedor_id] ?? 0))),
        ]);
    }

    public function crear(Request $request)
    {
        $usuario = JWTAuth::user();
        $datos = $request->validate([
            'solicitud_id' => 'required|integer',
            'cada_dias' => 'required|integer|between:7,120',
        ], ['cada_dias.between' => 'Elige entre 7 y 120 días.']);
        $solicitud = SolicitudServicio::where('cliente_id', $usuario->id)->whereNotIn('estado', ['rechazada', 'cancelada'])->find($datos['solicitud_id']);
        if (!$solicitud) {
            return response()->json(['mensaje' => 'Solicitud no encontrada.'], 404);
        }
        // Una sola repetición por proveedor y servicio
        $cita = CitaRecurrente::updateOrCreate(
            ['cliente_id' => $usuario->id, 'proveedor_id' => $solicitud->proveedor_id, 'servicio_id' => $solicitud->servicio_id],
            ['solicitud_origen_id' => $solicitud->id, 'cada_dias' => $datos['cada_dias'], 'activa' => true,
                'proxima_fecha' => self::siguiente(Carbon::parse($solicitud->fecha), $datos['cada_dias'])]
        );

        return response()->json(['mensaje' => 'Listo. Te propondremos la cita a tiempo y tú la confirmas.', 'cita' => $cita], 201);
    }

    public function actualizar(Request $request, $id)
    {
        $cita = CitaRecurrente::where('cliente_id', JWTAuth::user()->id)->find($id);
        if (!$cita) {
            return response()->json(['mensaje' => 'Cita no encontrada.'], 404);
        }
        $datos = $request->validate([
            'activa' => 'boolean',
            'cada_dias' => 'integer|between:7,120',
            'proxima_fecha' => 'date|after:today',
            'saltar' => 'boolean',
        ], ['proxima_fecha.after' => 'Elige una fecha futura.']);
        if ($datos['saltar'] ?? false) {
            $datos['proxima_fecha'] = $cita->proxima_fecha->copy()->addDays($cita->cada_dias);
        }
        unset($datos['saltar']);
        if (($datos['activa'] ?? false) && !isset($datos['proxima_fecha'])) {
            $datos['proxima_fecha'] = self::siguiente($cita->proxima_fecha->copy()->subDays($cita->cada_dias), $cita->cada_dias);
        }
        $cita->update($datos);

        return response()->json(['mensaje' => 'Cita actualizada.', 'cita' => $cita]);
    }

    public function eliminar($id)
    {
        $borradas = CitaRecurrente::where('cliente_id', JWTAuth::user()->id)->whereKey($id)->delete();

        return $borradas
            ? response()->json(['mensaje' => 'Ya no se repetirá.'])
            : response()->json(['mensaje' => 'Cita no encontrada.'], 404);
    }

    /** Primera repetición que cae después de hoy. */
    private static function siguiente(Carbon $desde, int $cadaDias): Carbon
    {
        do {
            $desde = $desde->copy()->addDays($cadaDias);
        } while ($desde->lte(today()));

        return $desde;
    }
}
