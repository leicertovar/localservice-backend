<?php

namespace App\Http\Controllers;

use App\Models\MovimientoPuntos;
use App\Models\Notificacion;
use App\Models\SolicitudServicio;
use App\Services\PagosProtegidos;
use App\Services\Planes;
use App\Services\Puntos;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Pago protegido de los servicios (demostración) y puntos del cliente. */
class PagoController extends Controller
{
    /** El cliente paga una cotización (y con eso la acepta) o un trabajo ya aceptado. */
    public function pagarSolicitud(Request $request, $id)
    {
        $cliente = JWTAuth::user();
        $datos = $request->validate([
            'metodo_pago' => 'required|in:' . implode(',', PagosProtegidos::METODOS),
            'usar_puntos' => 'boolean',
        ], ['metodo_pago.required' => 'Elige cómo quieres pagar.']);

        return DB::transaction(function () use ($cliente, $id, $datos) {
            $solicitud = SolicitudServicio::where('cliente_id', $cliente->id)->lockForUpdate()->find($id);
            if (!$solicitud) {
                return response()->json(['mensaje' => 'Solicitud no encontrada.'], 404);
            }
            if (!in_array($solicitud->estado, ['cotizado', 'aceptada', 'en_curso'], true) || (int) $solicitud->monto_cotizado < 1) {
                return response()->json(['mensaje' => 'Esta solicitud no tiene un valor por pagar.', 'estado' => $solicitud->estado], 409);
            }
            if ($solicitud->pago) {
                return response()->json(['mensaje' => 'Este servicio ya está pagado.'], 409);
            }
            $pago = PagosProtegidos::retenerSolicitud($solicitud, $datos['metodo_pago'], $datos['usar_puntos'] ?? false);
            if ($solicitud->estado === 'cotizado') {
                $solicitud->cambiarEstado('aceptada', $cliente->id, [], 'Pagada con pago protegido');
            }
            Notificacion::crear($solicitud->proveedor_id, 'pago', 'Cotización aceptada y pagada',
                "{$cliente->nombre} pagó " . PagosProtegidos::pesos($pago->monto) . ' para el ' . Carbon::parse($solicitud->fecha)->format('d/m/Y')
                    . '. Lo recibes cuando termines el trabajo.', "solicitud:{$solicitud->id}");

            return response()->json([
                'mensaje' => 'Tu dinero queda protegido. Es una demostración: no se hizo ningún cobro.',
                'pago' => $pago->makeVisible('codigo_cierre'),
                'solicitud' => $solicitud->fresh(),
            ], 201);
        });
    }

    /** El proveedor cierra el trabajo con el código que le da el cliente: queda confirmado y se libera el pago. */
    public function cerrarConCodigo(Request $request, $id)
    {
        $proveedor = JWTAuth::user();
        $solicitud = SolicitudServicio::where('proveedor_id', $proveedor->id)->find($id);
        if (!$solicitud) {
            return response()->json(['mensaje' => 'Solicitud no encontrada.'], 404);
        }
        $codigo = $request->validate(['codigo' => 'required|digits:4'], [
            'codigo.required' => 'Escribe el código de cierre.', 'codigo.digits' => 'El código tiene 4 dígitos.',
        ])['codigo'];
        if (!$solicitud->pago || $solicitud->pago->estado !== 'retenido' || $solicitud->confirmacion_cliente
            || !in_array($solicitud->estado, ['aceptada', 'en_curso', 'completada'], true)) {
            return response()->json(['mensaje' => 'Este trabajo no tiene un pago por liberar.', 'estado' => $solicitud->estado], 409);
        }
        if ($error = PagosProtegidos::revisarCodigo($solicitud->pago, $codigo)) {
            return response()->json(['mensaje' => $error, 'errors' => ['codigo' => [$error]]], 422);
        }

        DB::transaction(function () use ($solicitud, $proveedor) {
            $cierre = ['marcado_pagado' => true, 'confirmacion_cliente' => 'aceptado'];
            if ($solicitud->estado === 'completada') {
                $solicitud->update($cierre);
            } else {
                $solicitud->cambiarEstado('completada', $proveedor->id, [...$cierre, 'fecha_completado' => now()], 'Cerrada con el código del cliente');
            }
            PagosProtegidos::liberar($solicitud->pago);
        });
        Notificacion::crear($solicitud->cliente_id, 'solicitud', 'Trabajo terminado', "Le diste el código a {$proveedor->nombre}. Cuéntanos cómo te fue.", "solicitud:{$solicitud->id}");

        return response()->json(['mensaje' => 'Trabajo cerrado y pago liberado.', 'solicitud' => $solicitud->fresh(['pago'])]);
    }

    /** Comisión que tendría una cotización para este cliente (baja cuando vuelve). */
    public function comision($id)
    {
        $solicitud = SolicitudServicio::where('proveedor_id', JWTAuth::user()->id)->with('pago')->find($id);
        if (!$solicitud) {
            return response()->json(['mensaje' => 'Solicitud no encontrada.'], 404);
        }
        $primera = (float) Planes::de($solicitud->proveedor_id)['comision_servicio'][0];
        $porcentaje = $solicitud->pago?->porcentaje_comision ?? Planes::comisionServicio($solicitud->proveedor_id, $solicitud->cliente_id);

        return response()->json(['porcentaje' => $porcentaje, 'es_frecuente' => $porcentaje < $primera]);
    }

    public function puntos()
    {
        $id = JWTAuth::user()->id;

        return response()->json([
            'saldo' => Puntos::saldo($id),
            'valor' => Puntos::saldo($id) * Puntos::VALOR_PUNTO,
            'movimientos' => MovimientoPuntos::where('usuario_id', $id)->latest('id')->limit(30)->get(['id', 'puntos', 'motivo', 'created_at']),
        ]);
    }
}
