<?php

namespace App\Http\Controllers;

use App\Models\AlertaAcuerdo;
use App\Models\Mensaje;
use App\Models\Notificacion;
use App\Models\Pago;
use App\Models\Sancion;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Services\AcuerdoJusto;
use App\Services\Planes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Acuerdo justo: estado del usuario, reportes, apelaciones y revisión del equipo. */
class AcuerdoController extends Controller
{
    public function miEstado()
    {
        $usuario = JWTAuth::user();

        return response()->json([
            'al_dia' => AcuerdoJusto::vigentes($usuario->id)->isEmpty(),
            'sanciones' => Sancion::where('usuario_id', $usuario->id)->latest('id')->limit(20)->get()
                ->map(fn ($s) => $this->presentarSancion($s)),
            'comision_servicio' => $usuario->rol_id === 2 ? Planes::de($usuario->id)['comision_servicio'] : null,
        ]);
    }

    /** Reportar a alguien que pidió cerrar por fuera. */
    public function reportar(Request $request)
    {
        $usuario = JWTAuth::user();
        $datos = $request->validate([
            'usuario_id' => 'required|uuid|exists:usuarios,id',
            'detalle' => 'required|string|min:10|max:500',
        ], ['detalle.required' => 'Cuéntanos qué te propuso.', 'detalle.min' => 'Cuéntanos un poco más (mínimo 10 caracteres).']);
        $conversaron = Mensaje::where(fn ($q) => $q->where('emisor_id', $usuario->id)->where('receptor_id', $datos['usuario_id']))
            ->orWhere(fn ($q) => $q->where('emisor_id', $datos['usuario_id'])->where('receptor_id', $usuario->id))->exists();
        if (!$conversaron) {
            return response()->json(['mensaje' => 'Solo puedes reportar a alguien con quien hayas hablado.'], 422);
        }
        $repetido = AlertaAcuerdo::where('origen', 'reporte')->where('estado', 'pendiente')
            ->where('usuario_id', $datos['usuario_id'])->where('otro_usuario_id', $usuario->id)->exists();
        if ($repetido) {
            return response()->json(['mensaje' => 'Ya recibimos tu reporte y lo estamos revisando.'], 409);
        }
        AcuerdoJusto::alertar(Usuario::find($datos['usuario_id']), $usuario->id, 'reporte', 'reporte', $datos['detalle']);

        return response()->json(['mensaje' => 'Gracias por avisar. Lo revisará una persona del equipo.'], 201);
    }

    public function apelar(Request $request, $id)
    {
        $sancion = Sancion::where('usuario_id', JWTAuth::user()->id)->find($id);
        if (!$sancion) {
            return response()->json(['mensaje' => 'Aviso no encontrado.'], 404);
        }
        $texto = $request->validate(['texto' => 'required|string|min:20|max:2000'], [
            'texto.required' => 'Cuéntanos qué pasó.', 'texto.min' => 'Cuéntanos un poco más (mínimo 20 caracteres).',
        ])['texto'];
        if (!$this->puedeApelar($sancion)) {
            return response()->json(['mensaje' => 'Este aviso ya no se puede apelar.'], 422);
        }
        $sancion->update(['apelacion' => $texto, 'apelada_en' => now(), 'apelacion_estado' => 'pendiente']);

        return response()->json(['mensaje' => 'Recibimos tu apelación. La revisará otra persona del equipo.', 'sancion' => $this->presentarSancion($sancion)]);
    }

    private function puedeApelar(Sancion $s): bool
    {
        return $s->estado === 'activa' && !$s->apelacion_estado && $s->created_at->gt(now()->subDays(AcuerdoJusto::DIAS_APELAR));
    }

    private function presentarSancion(Sancion $s): array
    {
        return [
            ...$s->only(['id', 'tipo', 'nota', 'estado', 'efecto_hasta', 'caduca_en', 'apelacion', 'apelacion_estado', 'created_at']),
            'vigente' => $s->estado === 'activa' && $s->caduca_en->isFuture(),
            'puede_apelar' => $this->puedeApelar($s),
        ];
    }

    // ---------- Administración ----------

    public function adminListar()
    {
        if ($error = $this->soloAdmin()) {
            return $error;
        }
        $personas = ['usuario:id,nombre,apellido,rol_id', 'otroUsuario:id,nombre,apellido'];
        $alertas = AlertaAcuerdo::with($personas)->orderByRaw("case when estado = 'pendiente' then 0 else 1 end")->latest('id')->limit(100)->get();
        $alertas->where('estado', 'pendiente')->each(fn ($a) => $a->setAttribute('siguiente_medida', AcuerdoJusto::siguienteMedida($a->usuario_id)));

        return response()->json([
            'alertas' => $alertas,
            'apelaciones' => Sancion::where('apelacion_estado', 'pendiente')->with(['usuario:id,nombre,apellido', 'alerta'])->oldest('apelada_en')->get(),
            'sanciones' => Sancion::where('estado', 'activa')->where('caduca_en', '>', now())->with('usuario:id,nombre,apellido')->latest('id')->limit(100)->get(),
        ]);
    }

    /** Una persona del equipo confirma (y aplica la medida que corresponde) o descarta la alerta. */
    public function adminResolver(Request $request, $id)
    {
        if ($error = $this->soloAdmin()) {
            return $error;
        }
        $datos = $request->validate(['decision' => 'required|in:confirmar,descartar', 'nota' => 'nullable|string|max:500']);

        return DB::transaction(function () use ($id, $datos) {
            $alerta = AlertaAcuerdo::where('estado', 'pendiente')->lockForUpdate()->find($id);
            if (!$alerta) {
                return response()->json(['mensaje' => 'Alerta no encontrada o ya revisada.'], 404);
            }
            $confirma = $datos['decision'] === 'confirmar';
            $alerta->update([
                'estado' => $confirma ? 'confirmada' : 'descartada', 'revisado_por' => JWTAuth::user()->id, 'revisado_en' => now(),
            ]);

            return response()->json([
                'mensaje' => $confirma ? 'Medida aplicada.' : 'Alerta descartada.',
                'sancion' => $confirma ? AcuerdoJusto::sancionar($alerta, $datos['nota'] ?? null) : null,
            ]);
        });
    }

    public function adminApelacion(Request $request, $id)
    {
        if ($error = $this->soloAdmin()) {
            return $error;
        }
        $acepta = $request->validate(['decision' => 'required|in:aceptar,rechazar'])['decision'] === 'aceptar';
        $sancion = Sancion::where('apelacion_estado', 'pendiente')->find($id);
        if (!$sancion) {
            return response()->json(['mensaje' => 'Apelación no encontrada o ya resuelta.'], 404);
        }
        $sancion->update(['apelacion_estado' => $acepta ? 'aceptada' : 'rechazada', ...($acepta ? ['estado' => 'anulada'] : [])]);
        Notificacion::crear($sancion->usuario_id, 'sistema', $acepta ? 'Aceptamos tu apelación' : 'Revisamos tu apelación',
            $acepta ? 'Quitamos la medida de tu cuenta.' : 'La medida se mantiene. Puedes escribir a soporte si tienes más información.', 'acuerdo');

        return response()->json(['mensaje' => $acepta ? 'Medida anulada.' : 'La medida se mantiene.']);
    }

    /** El equipo puede levantar una medida en cualquier momento (también una suspensión). */
    public function adminLevantar($id)
    {
        if ($error = $this->soloAdmin()) {
            return $error;
        }
        $sancion = Sancion::where('estado', 'activa')->find($id);
        if (!$sancion) {
            return response()->json(['mensaje' => 'Medida no encontrada.'], 404);
        }
        $sancion->update(['estado' => 'anulada']);
        Notificacion::crear($sancion->usuario_id, 'sistema', 'Quitamos una medida de tu cuenta', 'Ya no cuenta en tu historial.', 'acuerdo');

        return response()->json(['mensaje' => 'Medida levantada.']);
    }

    /** Ingresos (de demostración) y proveedores por plan. */
    public function adminIngresos()
    {
        if ($error = $this->soloAdmin()) {
            return $error;
        }
        $vigentes = Suscripcion::whereIn('estado', ['activa', 'cancelada'])->where('vence_en', '>', now())->get();
        $proveedores = Usuario::where('rol_id', 2)->where('esta_aprobado', true)->whereNull('eliminado_en')->count();
        $meses = collect(range(5, 0))->map(function ($atras) {
            $desde = now()->startOfMonth()->subMonths($atras);
            $hasta = $desde->copy()->addMonth();
            $comision = fn ($campo) => (int) Pago::whereNotNull($campo)->where('estado', 'liberado')->where('liberado_en', '>=', $desde)->where('liberado_en', '<', $hasta)->sum('comision');

            return [
                'mes' => $desde->format('Y-m'),
                'servicios' => $comision('solicitud_id'),
                'tienda' => $comision('pedido_id'),
                'planes' => (int) Suscripcion::where('inicia_en', '>=', $desde)->where('inicia_en', '<', $hasta)->sum('precio'),
            ];
        });

        return response()->json([
            'es_demo' => true,
            'meses' => $meses,
            'retenido' => (int) Pago::where('estado', 'retenido')->sum('monto'),
            'movido_mes' => (int) Pago::where('estado', '!=', 'reembolsado')->where('created_at', '>=', now()->startOfMonth())->sum('monto'),
            'planes' => collect(config('planes'))->map(fn ($p, $clave) => [
                'clave' => $clave, 'nombre' => $p['nombre'], 'precio' => $p['precio'],
                'proveedores' => $clave === 'base' ? max(0, $proveedores - $vigentes->pluck('usuario_id')->unique()->count()) : $vigentes->where('plan', $clave)->count(),
            ])->values(),
        ]);
    }

    private function soloAdmin()
    {
        return JWTAuth::user()->rol_id === 3 ? null : response()->json(['mensaje' => 'Acceso denegado.'], 403);
    }
}
