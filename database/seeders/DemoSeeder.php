<?php

namespace Database\Seeders;

use App\Models\AlertaAcuerdo;
use App\Models\CitaRecurrente;
use App\Models\Consentimiento;
use App\Models\Mensaje;
use App\Models\Pago;
use App\Models\PerfilCliente;
use App\Models\PerfilProveedor;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Resena;
use App\Models\Sancion;
use App\Models\Servicio;
use App\Models\SolicitudServicio;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Services\CalificacionProveedor;
use App\Services\Facturacion;
use App\Services\PagosProtegidos;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Datos ficticios para mostrar el rediseño y los planes al equipo:
 *   php artisan db:seed --class=DemoSeeder
 * Todas las cuentas terminan en @demo.test y usan la contraseña de CLAVE.
 */
class DemoSeeder extends Seeder
{
    public const CLAVE = 'Demo12345';

    /** Fecha en la que el seeder parece "vivir" mientras crea el historial. */
    private Carbon $hoy;

    public function run(): void
    {
        if (app()->isProduction()) {
            $this->command?->error('Los datos de demostración no se cargan en producción.');

            return;
        }
        if (Usuario::where('email', 'ana@demo.test')->exists()) {
            $this->command?->warn('Los datos de demostración ya existen.');

            return;
        }
        $this->call(RoleSeeder::class);
        $this->hoy = now()->copy();

        // Sin eventos: cargar el historial no debe enviar avisos en vivo ni notificaciones push
        try {
            Model::withoutEvents(fn () => DB::transaction(fn () => $this->crear()));
        } finally {
            Carbon::setTestNow();
        }
        $this->command?->info('Listo. Entra con ana@demo.test, andres@demo.test o admin@demo.test y la contraseña ' . self::CLAVE);
    }

    private function crear(): void
    {
        $this->usuario('admin', 'Equipo', 'LocalService', 3);
        $ana = $this->usuario('ana', 'Ana', 'Riascos', 1);
        $kevin = $this->usuario('kevin', 'Kevin', 'Solís', 1);
        $mateo = $this->usuario('mateo', 'Mateo', 'Ruiz', 1);
        $marcela = $this->usuario('marcela', 'Marcela', 'Torres', 1);
        $luis = $this->usuario('luis', 'Luis', 'Cuero', 1);
        foreach ([$ana, $kevin, $mateo, $marcela, $luis] as $c) {
            PerfilCliente::create(['usuario_id' => $c->id, 'direccion' => 'Calle 2 #5-40, El Cristal', 'ciudad' => 'Buenaventura']);
        }

        // clave, nombre, apellido, categoría, precio por hora, años, lat, lng, radio, plan, servicios, productos
        $proveedores = [
            ['andres', 'Andrés', 'Hurtado', 'Barbería', 25000, 6, 3.8812, -77.0262, 5, 'negocio',
                [['Corte clásico', '25000', '45 min'], ['Corte y barba', '38000', '1 h 10 min'], ['Diseño de cejas', '10000', '15 min']],
                [['Pomada mate 100 g', 28000, 16500, 24, 5], ['Aceite de barba 30 ml', 32000, 18000, 12, 5], ['Cepillo para fade', 12000, 6000, 8, 3], ['Shampoo mentol', 26000, 14000, 14, 3]]],
            ['carlos', 'Carlos', 'Mina', 'Plomería', 35000, 12, 3.8842, -77.0208, 8, 'impulso',
                [['Reparación de fugas', '60000', '2 h'], ['Cambio de grifería', '85000', '2 h'], ['Destape de tubería', '70000', '1 h 30 min']],
                [['Grifo monocontrol', 96000, 62000, 9, 2], ['Sifón flexible', 18500, 9000, 20, 5]]],
            ['yurany', 'Yurany', 'Caicedo', 'Manicure', 30000, 5, 3.8779, -77.0301, 6, 'impulso',
                [['Uñas semipermanentes', '45000', '1 h 30 min'], ['Manicure tradicional', '22000', '45 min']],
                [['Esmalte coral', 14500, 7000, 30, 6], ['Aceite de cutícula', 16000, 8000, 12, 4]]],
            ['oscar', 'Óscar', 'Rentería', 'Electricidad', 32000, 9, 3.8868, -77.0169, 10, 'base',
                [['Instalación de lámparas', '40000', '1 h'], ['Revisión eléctrica', '55000', '2 h']],
                [['Bombillo LED 9 W', 7900, 4200, 60, 10], ['Tomacorriente doble', 11000, 6000, 25, 5]]],
            ['jhon', 'Jhon', 'Valencia', 'Barbería', 22000, 3, 3.8760, -77.0225, 4, 'base', [['Corte a domicilio', '28000', '1 h']], []],
            ['luz', 'Luz Dary', 'Angulo', 'Limpieza', 20000, 8, 3.8895, -77.0244, 7, 'base', [['Limpieza de apartamento', '80000', '4 h']], []],
            ['edwin', 'Edwin', 'Lerma', 'Carpintería', 30000, 15, 3.8825, -77.0148, 9, 'base', [['Arreglo de muebles', '65000', '3 h'], ['Puertas a medida', '320000', '2 días']], []],
            ['diana', 'Diana', 'Mosquera', 'Cuidado de Mascotas', 18000, 4, 3.8748, -77.0189, 5, 'base', [['Baño y corte canino', '48000', '1 h 30 min']], []],
        ];
        $p = [];
        $servicios = [];
        foreach ($proveedores as [$clave, $nombre, $apellido, $categoria, $hora, $anios, $lat, $lng, $radio, $plan, $lista, $productos]) {
            $u = $p[$clave] = $this->usuario($clave, $nombre, $apellido, 2);
            PerfilProveedor::create([
                'usuario_id' => $u->id, 'categoria_servicio' => $categoria, 'precio_por_hora' => $hora, 'anios_experiencia' => $anios,
                'biografia' => "Trabajo en {$categoria} hace {$anios} años en Buenaventura. Cumplo la hora acordada y dejo todo limpio al terminar.",
                'habilidades' => implode(', ', array_column($lista, 0)), 'horario_atencion' => 'Lunes a sábado, 8:00 a 18:00',
                'ciudad' => 'Buenaventura', 'latitud' => $lat, 'longitud' => $lng, 'radio_cobertura_km' => $radio,
                'barrios_cobertura' => ['El Cristal', 'Centro', 'Pueblo Nuevo'], 'esta_verificado' => true,
                // Quienes no venden productos ven el mapa en la barra inferior
                'pestana_inferior' => $productos ? 'negocio' : 'mapa',
            ]);
            foreach ($lista as [$servicio, $precio]) {
                $servicios[$clave][] = Servicio::create([
                    'usuario_id' => $u->id, 'nombre' => $servicio, 'categoria' => $categoria, 'precio' => $precio,
                    'descripcion' => 'Incluye materiales básicos y revisión final contigo.', 'zona' => 'Centro y El Cristal', 'tipo_cobro' => 'fijo', 'esta_activo' => true,
                ]);
            }
            foreach ($productos as [$producto, $precio, $costo, $unidades, $minimo]) {
                $this->en($this->hoy->copy()->subDays(65));
                $nuevo = Producto::create([
                    'usuario_id' => $u->id, 'nombre' => $producto, 'categoria' => $categoria, 'precio' => $precio, 'costo' => $costo,
                    'existencias' => 0, 'existencias_minimas' => $minimo, 'esta_activo' => true,
                    'descripcion' => 'El mismo que uso en mi trabajo. Lo puedes recoger en tu cita o pedirlo a domicilio.',
                ]);
                $nuevo->mover('entrada', $unidades, 'Compra a proveedor');
            }
            if ($plan !== 'base') {
                foreach ([2, 1, 0] as $meses) {
                    $inicio = $this->hoy->copy()->subDays(12)->subMonthsNoOverflow($meses);
                    $this->en($inicio);
                    Suscripcion::create([
                        'usuario_id' => $u->id, 'plan' => $plan, 'periodo' => 'mensual', 'precio' => config("planes.{$plan}.precio"),
                        'estado' => $meses ? 'reemplazada' : 'activa', 'inicia_en' => $inicio, 'vence_en' => $inicio->copy()->addMonthNoOverflow(), 'es_demo' => true,
                    ]);
                }
            }
        }

        // Historial de trabajos terminados: [cliente, proveedor, servicio, hace cuántos días, estrellas, comentario, respuesta]
        $historial = [
            [$ana, 'andres', 1, 76, 5, null, null], [$ana, 'andres', 1, 61, null, null, null], [$ana, 'andres', 1, 46, null, null, null],
            [$ana, 'andres', 1, 31, null, null, null], [$ana, 'andres', 1, 16, 5, 'Llegó a tiempo y el corte quedó como lo pedí.', 'Gracias, Ana. Nos vemos en 15 días.'],
            [$mateo, 'andres', 0, 52, 5, 'Muy buen trabajo, volveré.', null], [$mateo, 'andres', 0, 38, null, null, null], [$mateo, 'andres', 1, 9, null, null, null],
            [$kevin, 'andres', 0, 44, 4, 'Muy bueno con los niños.', null], [$kevin, 'andres', 0, 3, null, null, null],
            [$marcela, 'andres', 0, 58, 5, 'Puntual y muy detallista. Mi hijo quedó feliz con el corte.', 'Con gusto, Marcela.'], [$luis, 'andres', 2, 24, 5, 'Rápido y amable.', null],
            [$ana, 'yurany', 0, 22, 5, 'Muy cuidadosa. Los esmaltes duraron tres semanas.', null], [$marcela, 'yurany', 0, 12, 5, 'Excelente atención.', null],
            [$ana, 'oscar', 0, 35, 4, 'Buen trabajo, aunque llegó 20 minutos tarde.', null], [$luis, 'oscar', 1, 18, 5, 'Explicó todo muy bien.', null],
            [$kevin, 'carlos', 0, 27, 5, 'Arregló la fuga en una hora.', 'Gracias por la confianza.'], [$marcela, 'carlos', 2, 8, 5, 'Dejó todo limpio.', null],
            [$mateo, 'jhon', 0, 20, 5, 'Llegó hasta la casa sin problema.', null], [$luis, 'luz', 0, 14, 5, 'La casa quedó impecable.', null],
            [$kevin, 'edwin', 0, 40, 4, 'El mueble quedó firme.', null], [$ana, 'diana', 0, 50, 5, 'Trató muy bien a mi perro.', null],
        ];
        foreach ($historial as [$cliente, $clave, $servicio, $dias, $estrellas, $comentario, $respuesta]) {
            $s = $this->trabajo($cliente, $p[$clave], $servicios[$clave][$servicio], $dias, 'completada');
            PagosProtegidos::liberar($s->pago);
            if ($estrellas) {
                Resena::create([
                    'cliente_id' => $cliente->id, 'proveedor_id' => $p[$clave]->id, 'solicitud_id' => $s->id,
                    'calificacion' => $estrellas, 'comentario' => $comentario ?? 'Todo muy bien.', 'respuesta_proveedor' => $respuesta,
                ]);
            }
        }

        // Pedidos de la tienda: [cliente, proveedor, [[índice, cantidad]], entrega, hace días, estado]
        foreach ([
            [$mateo, 'andres', [[0, 2], [2, 1]], 'domicilio', 41, 'entregado'], [$kevin, 'andres', [[0, 1]], 'recoger', 26, 'entregado'],
            [$marcela, 'andres', [[1, 2], [3, 1]], 'domicilio', 17, 'entregado'], [$ana, 'andres', [[1, 1], [2, 2]], 'recoger', 10, 'entregado'],
            [$luis, 'andres', [[1, 5], [2, 5]], 'domicilio', 4, 'entregado'], [$ana, 'andres', [[0, 1]], 'domicilio', 0, 'en_camino'],
            [$kevin, 'andres', [[0, 1], [3, 1]], 'recoger', 0, 'pagado'], [$ana, 'carlos', [[0, 1]], 'domicilio', 19, 'entregado'],
            [$marcela, 'yurany', [[0, 2]], 'domicilio', 6, 'entregado'], [$luis, 'oscar', [[0, 6]], 'recoger', 13, 'entregado'],
        ] as [$cliente, $clave, $items, $entrega, $dias, $estado]) {
            $this->pedido($cliente, $p[$clave], $items, $entrega, $dias, $estado);
        }

        // Solicitudes abiertas, para ver cada momento del acuerdo
        $this->trabajo($ana, $p['carlos'], $servicios['carlos'][1], -3, 'cotizado', '09:00', 'La llave de la cocina gotea y quiero cambiarla.');
        $aceptada = $this->trabajo($ana, $p['andres'], $servicios['andres'][1], 0, 'aceptada', '10:00', 'Corte bajo a los lados y arreglo de barba.');
        $this->trabajo($ana, $p['yurany'], $servicios['yurany'][0], -6, 'pendiente', '15:00', 'Semipermanentes en tono coral.');
        $this->trabajo($kevin, $p['andres'], $servicios['andres'][0], -2, 'pendiente', '16:00', 'Es para mi hijo de 8 años, a domicilio.', [3.9420, -76.9810], 'Kilómetro 7, Zacarías');
        $this->trabajo($marcela, $p['andres'], $servicios['andres'][1], -1, 'pendiente', '11:00', 'Corte bajo a los lados y arreglo de barba.');
        $this->trabajo($mateo, $p['andres'], $servicios['andres'][0], -1, 'aceptada', '09:00', 'Corte clásico, como siempre.');
        $disputa = $this->trabajo($luis, $p['andres'], $servicios['andres'][2], 1, 'completada', '14:00', 'Diseño de cejas.');
        $disputa->update(['confirmacion_cliente' => 'rechazado', 'queja_cliente' => 'Un lado quedó más corto que el otro.', 'estado_disputa' => 'pendiente_proveedor']);

        $this->en($this->hoy);
        CitaRecurrente::create(['cliente_id' => $ana->id, 'proveedor_id' => $p['andres']->id, 'servicio_id' => $servicios['andres'][1]->id,
            'solicitud_origen_id' => $aceptada->id, 'cada_dias' => 15, 'proxima_fecha' => $this->hoy->copy()->addDays(15), 'activa' => true]);

        // Facturas a empresas, fuera de la app
        Facturacion::crear(['proveedor_id' => $p['andres']->id, 'cliente_nombre' => 'Hotel Estación', 'cliente_documento' => 'NIT 835.000.123',
            'estado' => 'pendiente', 'vence_en' => $this->hoy->copy()->addDays(10)], [['descripcion' => 'Corte clásico', 'tipo' => 'servicio', 'cantidad' => 4, 'precio' => 25000]]);

        // Conversaciones
        foreach ([
            [$ana, $p['andres'], 'Hola, Andrés. ¿Te sirve hoy a las 10:00?', 180, false], [$p['andres'], $ana, 'Claro que sí, Ana. Allá te espero.', 172, false],
            [$ana, $p['andres'], '¿Tienes todavía la pomada mate?', 60, false], [$p['andres'], $ana, 'Sí, te la dejo separada para la cita.', 52, false],
            [$p['carlos'], $ana, 'Buenas, le envié la cotización. Incluye el grifo y un mes de garantía.', 45, false],
            [$kevin, $p['andres'], '¿Atiendes en Zacarías?', 30, false], [$p['jhon'], $mateo, 'Mejor págame por fuera, mi número es •••', 600, true],
        ] as [$de, $para, $texto, $minutos, $oculto]) {
            $this->en($this->hoy->copy()->subMinutes($minutos));
            $m = Mensaje::create(['emisor_id' => $de->id, 'receptor_id' => $para->id, 'contenido' => $texto, 'tipo' => 'texto', 'leido' => $minutos > 55, 'contacto_oculto' => $oculto]);
            if ($oculto) {
                AlertaAcuerdo::create(['usuario_id' => $de->id, 'otro_usuario_id' => $para->id, 'mensaje_id' => $m->id, 'origen' => 'chat', 'motivo' => 'telefono', 'fragmento' => '310 555 0142 / por fuera']);
            }
        }
        // Un aviso con apelación, para mostrar la revisión del equipo
        $this->en($this->hoy->copy()->subDays(2));
        $alerta = AlertaAcuerdo::create(['usuario_id' => $p['edwin']->id, 'otro_usuario_id' => $kevin->id, 'origen' => 'reporte', 'motivo' => 'reporte',
            'fragmento' => 'Me pidió pagarle en efectivo para ahorrarse la comisión.', 'estado' => 'confirmada']);
        Sancion::create(['usuario_id' => $p['edwin']->id, 'alerta_id' => $alerta->id, 'tipo' => 'aviso', 'caduca_en' => $this->hoy->copy()->addMonths(6),
            'apelacion' => 'Hablaba de comprar un repuesto en la ferretería, no del trabajo.', 'apelada_en' => $this->hoy, 'apelacion_estado' => 'pendiente']);

        foreach ($p as $u) {
            CalificacionProveedor::recalcular($u->id);
        }
        // Los avisos del historial ya fueron leídos
        DB::table('notificaciones')->where('created_at', '<', $this->hoy->copy()->subDays(2))->update(['leida' => true]);
    }

    private function usuario(string $clave, string $nombre, string $apellido, int $rol): Usuario
    {
        static $telefono = 3105550100;
        $u = new Usuario(['nombre' => $nombre, 'apellido' => $apellido, 'email' => "{$clave}@demo.test", 'telefono' => (string) $telefono++,
            'password' => Hash::make(self::CLAVE), 'rol_id' => $rol, 'esta_aprobado' => true]);
        // withoutEvents también apaga el evento que asigna el UUID
        $u->id ??= (string) \Illuminate\Support\Str::uuid();
        $u->save();
        Consentimiento::registrar($u, 'terminos', true, 'web');
        Consentimiento::registrar($u, 'privacidad', true, 'web');

        return $u;
    }

    /** Solicitud en el estado pedido; $dias negativos son fechas futuras. */
    private function trabajo(Usuario $cliente, Usuario $proveedor, Servicio $servicio, int $dias, string $estado, string $hora = '10:00',
        string $descripcion = 'Lo de siempre, por favor.', array $punto = [3.8790, -77.0235], string $direccion = 'Calle 2 #5-40, El Cristal'): SolicitudServicio
    {
        $fecha = $this->hoy->copy()->subDays($dias);
        $this->en($dias > 0 ? $fecha->copy()->subDay() : $this->hoy->copy()->subHours(6));
        $s = SolicitudServicio::create([
            'cliente_id' => $cliente->id, 'proveedor_id' => $proveedor->id, 'servicio_id' => $servicio->id, 'fecha' => $fecha->toDateString(), 'hora' => $hora,
            'direccion' => $direccion, 'descripcion' => $descripcion, 'telefono' => $cliente->telefono, 'latitud' => $punto[0], 'longitud' => $punto[1], 'estado' => 'pendiente',
        ]);
        $s->eventos()->create(['estado' => 'pendiente', 'actor_id' => $cliente->id]);
        if ($estado === 'pendiente') {
            return $s;
        }
        Carbon::setTestNow(now()->addMinutes(12));
        $s->cambiarEstado('cotizado', $proveedor->id, ['monto_cotizado' => $servicio->precio, 'tiempo_estimado' => '1 h 10 min', 'garantia' => '7 días']);
        if ($estado === 'cotizado') {
            return $s;
        }
        Carbon::setTestNow(now()->addMinutes(30));
        PagosProtegidos::retenerSolicitud($s, 'nequi', false);
        $s->cambiarEstado('aceptada', $cliente->id);
        if ($estado === 'completada') {
            $this->en($fecha);
            $s->cambiarEstado('en_curso', $proveedor->id);
            $s->cambiarEstado('completada', $proveedor->id, ['fecha_completado' => now(), 'marcado_pagado' => true, 'confirmacion_cliente' => 'aceptado']);
        }

        return $s->load('pago');
    }

    private function pedido(Usuario $cliente, Usuario $proveedor, array $items, string $entrega, int $dias, string $estado): void
    {
        $this->en($dias ? $this->hoy->copy()->subDays($dias) : $this->hoy->copy()->subHours(4));
        $productos = Producto::where('usuario_id', $proveedor->id)->orderBy('id')->get();
        $lineas = array_map(fn ($i) => [$productos[$i[0]], min($i[1], $productos[$i[0]]->existencias)], $items);
        $subtotal = array_sum(array_map(fn ($l) => $l[0]->precio * $l[1], $lineas));
        $envio = $entrega === 'domicilio' ? 5000 : 0;
        $pedido = Pedido::create([
            'cliente_id' => $cliente->id, 'proveedor_id' => $proveedor->id, 'estado' => $estado, 'entrega' => $entrega,
            'direccion' => $envio ? 'Calle 2 #5-40, El Cristal' : null, 'telefono' => $cliente->telefono, 'subtotal' => $subtotal, 'costo_envio' => $envio, 'total' => $subtotal + $envio,
            'preparado_en' => $estado === 'pagado' ? null : now()->addMinutes(35), 'enviado_en' => $envio && $estado !== 'pagado' ? now()->addHours(2) : null,
            'entregado_en' => $estado === 'entregado' ? now()->addHours(3) : null,
        ]);
        foreach ($lineas as [$producto, $cantidad]) {
            $pedido->items()->create(['producto_id' => $producto->id, 'nombre' => $producto->nombre, 'precio' => $producto->precio, 'cantidad' => $cantidad]);
            $producto->mover('venta', -$cantidad, "Pedido {$pedido->id}");
        }
        $pago = PagosProtegidos::retenerPedido($pedido, 'nequi');
        if ($estado === 'entregado') {
            PagosProtegidos::liberar(Pago::find($pago->id));
        }
    }

    private function en(Carbon $fecha): void
    {
        Carbon::setTestNow($fecha->isAfter($this->hoy) ? $this->hoy : $fecha);
    }
}
