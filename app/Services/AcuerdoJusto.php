<?php

namespace App\Services;

use App\Models\AlertaAcuerdo;
use App\Models\Notificacion;
use App\Models\Pedido;
use App\Models\Sancion;
use App\Models\SolicitudServicio;
use App\Models\Usuario;
use Illuminate\Support\Collection;

/**
 * Reglas contra cerrar tratos por fuera. El sistema solo detecta y avisa: siempre decide una persona
 * del equipo, y quien recibe una sanción puede apelarla.
 */
class AcuerdoJusto
{
    public const MESES_CADUCIDAD = 6;
    public const DIAS_SIN_VISIBILIDAD = 15;
    public const DIAS_APELAR = 5;

    private const ESCALA = ['aviso', 'sin_visibilidad', 'suspension'];

    /** Ya hay un trato en firme entre los dos: pueden compartir teléfono y dirección. */
    public static function tienenTrato(string $a, string $b): bool
    {
        $entre = fn ($q) => $q->where(fn ($q) => $q->where('cliente_id', $a)->where('proveedor_id', $b))
            ->orWhere(fn ($q) => $q->where('cliente_id', $b)->where('proveedor_id', $a));

        return SolicitudServicio::whereIn('estado', ['aceptada', 'en_curso', 'completada'])->where($entre)->exists()
            || Pedido::where('estado', '!=', 'cancelado')->where($entre)->exists();
    }

    /** Sanciones que todavía cuentan. */
    public static function vigentes(string $usuarioId): Collection
    {
        return Sancion::where('usuario_id', $usuarioId)->where('estado', 'activa')
            ->where('caduca_en', '>', now())->latest('id')->get();
    }

    public static function suspendido(string $usuarioId): bool
    {
        return Sancion::where('usuario_id', $usuarioId)->where('estado', 'activa')->where('tipo', 'suspension')->exists();
    }

    /** Proveedores que no deben aparecer en búsquedas ni en la tienda. */
    public static function ocultos(): Collection
    {
        return Sancion::where('estado', 'activa')
            ->where(fn ($q) => $q->where('tipo', 'suspension')
                ->orWhere(fn ($q) => $q->where('tipo', 'sin_visibilidad')->where('efecto_hasta', '>', now())))
            ->pluck('usuario_id')->unique()->values();
    }

    /** Medida que corresponde al siguiente incumplimiento confirmado. */
    public static function siguienteMedida(string $usuarioId): string
    {
        return self::ESCALA[min(self::vigentes($usuarioId)->count(), count(self::ESCALA) - 1)];
    }

    public static function sancionar(AlertaAcuerdo $alerta, ?string $nota): Sancion
    {
        $tipo = self::siguienteMedida($alerta->usuario_id);
        $sancion = Sancion::create([
            'usuario_id' => $alerta->usuario_id,
            'alerta_id' => $alerta->id,
            'tipo' => $tipo,
            'nota' => $nota,
            'efecto_hasta' => $tipo === 'sin_visibilidad' ? now()->addDays(self::DIAS_SIN_VISIBILIDAD) : null,
            // Una suspensión no caduca sola: solo la levanta el equipo o una apelación
            'caduca_en' => $tipo === 'suspension' ? now()->addYears(50) : now()->addMonths(self::MESES_CADUCIDAD),
        ]);
        Notificacion::crear($alerta->usuario_id, 'sistema', [
            'aviso' => 'Recibiste un aviso',
            'sin_visibilidad' => 'No aparecerás en búsquedas por ' . self::DIAS_SIN_VISIBILIDAD . ' días',
            'suspension' => 'Tu cuenta quedó suspendida',
        ][$tipo], 'Revisamos un intento de cerrar el trato por fuera de la app. Puedes apelar en los próximos '
            . self::DIAS_APELAR . ' días desde Mi acuerdo justo.', 'acuerdo');

        return $sancion;
    }

    public static function alertar(Usuario $quien, ?string $otroId, string $origen, string $motivo, string $fragmento, ?int $mensajeId = null): AlertaAcuerdo
    {
        return AlertaAcuerdo::create([
            'usuario_id' => $quien->id, 'otro_usuario_id' => $otroId, 'mensaje_id' => $mensajeId,
            'origen' => $origen, 'motivo' => $motivo, 'fragmento' => $fragmento,
        ]);
    }
}
