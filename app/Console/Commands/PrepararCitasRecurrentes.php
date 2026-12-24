<?php

namespace App\Console\Commands;

use App\Models\CitaRecurrente;
use App\Models\Notificacion;
use App\Models\SolicitudServicio;
use App\Services\AcuerdoJusto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PrepararCitasRecurrentes extends Command
{
    /** Con cuántos días de anticipación se propone la cita. */
    private const ANTICIPACION = 3;

    protected $signature = 'citas:recurrentes';
    protected $description = 'Crea la siguiente solicitud de las citas que se repiten, con el mismo precio, para que el cliente la confirme';

    public function handle(): void
    {
        $citas = CitaRecurrente::where('activa', true)->whereDate('proxima_fecha', '<=', today()->addDays(self::ANTICIPACION))
            ->with(['origen', 'proveedor', 'cliente', 'servicio'])->get();
        $creadas = 0;

        foreach ($citas as $cita) {
            $origen = $cita->origen;
            $proveedor = $cita->proveedor;
            $fecha = $cita->proxima_fecha->copy();
            while ($cita->proxima_fecha->lte(today()->addDays(self::ANTICIPACION))) {
                $cita->proxima_fecha = $cita->proxima_fecha->copy()->addDays($cita->cada_dias);
            }
            if (!$origen || !$proveedor?->esta_aprobado || $proveedor->desactivado_en || $proveedor->eliminado_en
                || $cita->cliente?->desactivado_en || $cita->cliente?->eliminado_en || AcuerdoJusto::suspendido($proveedor->id) || $fecha->lt(today())) {
                $cita->save();
                continue;
            }
            DB::transaction(function () use ($cita, $origen, $fecha) {
                $conPrecio = (int) $origen->monto_cotizado > 0;
                $nueva = SolicitudServicio::create([
                    ...$origen->only(['cliente_id', 'proveedor_id', 'servicio_id', 'hora', 'direccion', 'descripcion', 'telefono', 'latitud', 'longitud']),
                    ...($conPrecio ? $origen->only(['monto_cotizado', 'tiempo_estimado', 'garantia', 'detalles_cotizacion']) : []),
                    'fecha' => $fecha->toDateString(),
                    'estado' => $conPrecio ? 'cotizado' : 'pendiente',
                ]);
                $nueva->eventos()->create(['estado' => $nueva->estado, 'nota' => 'Cita que se repite']);
                $cita->save();
                Notificacion::crear($cita->cliente_id, 'solicitud', 'Tu próxima cita está lista',
                    ($cita->servicio?->nombre ?? 'Tu servicio') . ' para el ' . $fecha->format('d/m/Y') . ($conPrecio ? '. Confírmala y págala.' : '.'), "solicitud:{$nueva->id}");
                Notificacion::crear($cita->proveedor_id, 'solicitud', 'Un cliente repite contigo',
                    "{$cita->cliente->nombre} tiene su próxima cita el " . $fecha->format('d/m/Y') . '.', "solicitud:{$nueva->id}");
            });
            $creadas++;
        }
        $this->info("Citas preparadas: {$creadas}.");
    }
}
