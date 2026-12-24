<?php

use App\Models\AlertaAcuerdo;
use App\Models\CitaRecurrente;
use App\Models\Factura;
use App\Models\Mensaje;
use App\Models\Pago;
use App\Models\PerfilProveedor;
use App\Models\Producto;
use App\Models\Sancion;
use App\Models\SolicitudServicio;
use App\Models\Suscripcion;
use App\Models\Usuario;
use App\Services\Puntos;
use App\Support\DetectorContacto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['broadcasting.default' => 'null']);
    foreach ([1 => 'cliente', 2 => 'proveedor', 3 => 'administrador'] as $id => $nombre) {
        DB::table('roles')->insertOrIgnore(['id' => $id, 'nombre' => $nombre, 'nombre_mostrar' => ucfirst($nombre)]);
    }
});

function persona(int $rol, string $nombre = 'Ana', string $plan = 'base'): Usuario
{
    $u = Usuario::create([
        'nombre' => $nombre, 'apellido' => 'Prueba', 'email' => uniqid() . '@ejemplo.com', 'telefono' => (string) random_int(3000000000, 3999999999),
        'password' => 'Clave#Segura123', 'rol_id' => $rol, 'esta_aprobado' => true,
    ]);
    if ($rol === 2) {
        PerfilProveedor::create(['usuario_id' => $u->id, 'categoria_servicio' => 'Barbería', 'calificacion' => 4.9, 'latitud' => 3.88, 'longitud' => -77.03, 'radio_cobertura_km' => 5]);
        if ($plan !== 'base') {
            Suscripcion::create(['usuario_id' => $u->id, 'plan' => $plan, 'precio' => 1, 'estado' => 'activa', 'inicia_en' => now(), 'vence_en' => now()->addMonth()]);
        }
    }

    return $u;
}

/** Petición con la sesión de esa persona. */
function como($prueba, Usuario $u)
{
    // Cada petición empieza de cero, como en producción
    app('auth')->forgetGuards();
    foreach (['auth.driver', 'tymon.jwt', 'tymon.jwt.auth', 'tymon.jwt.provider.auth'] as $servicio) {
        app()->forgetInstance($servicio);
    }
    JWTAuth::clearResolvedInstances();

    return $prueba->withHeader('Authorization', 'Bearer ' . JWTAuth::fromUser($u));
}

function solicitudDe(Usuario $cliente, Usuario $proveedor, array $cambios = []): SolicitudServicio
{
    return SolicitudServicio::create([
        'cliente_id' => $cliente->id, 'proveedor_id' => $proveedor->id, 'fecha' => today()->toDateString(), 'hora' => '10:00',
        'direccion' => 'Calle 2 #5-40, El Cristal', 'descripcion' => 'Corte y barba', 'telefono' => '3124567890',
        'latitud' => 3.880123, 'longitud' => -77.031987, 'monto_cotizado' => '38000', 'tiempo_estimado' => '1 hora', 'estado' => 'cotizado', ...$cambios,
    ]);
}

function productoDe(Usuario $proveedor, array $cambios = []): Producto
{
    return Producto::create([
        'usuario_id' => $proveedor->id, 'nombre' => 'Pomada mate', 'categoria' => 'Barbería', 'precio' => 28000, 'costo' => 16500,
        'existencias' => 10, 'existencias_minimas' => 3, ...$cambios,
    ]);
}

// ---------- Pago protegido ----------

it('pagar la cotización la acepta, retiene el dinero y solo el cliente ve el código', function () {
    [$ana, $andres] = [persona(1), persona(2, 'Andrés', 'impulso')];
    $s = solicitudDe($ana, $andres);

    $codigo = como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse'])
        ->assertCreated()->assertJsonPath('pago.estado', 'retenido')->assertJsonPath('pago.comision', 3040)->assertJsonPath('pago.es_demo', true)
        ->json('pago.codigo_cierre');
    expect($codigo)->toMatch('/^\d{4}$/')->and($s->fresh()->estado)->toBe('aceptada');

    como($this, $ana)->getJson("/api/solicitudes/{$s->id}")->assertJsonPath('pago.codigo_cierre', $codigo);
    como($this, $andres)->getJson("/api/solicitudes/{$s->id}")->assertJsonMissingPath('pago.codigo_cierre')->assertJsonPath('pago.neto_proveedor', 34960);
    como($this, $andres)->getJson('/api/proveedor/solicitudes')->assertJsonMissingPath('0.pago.codigo_cierre');
    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse'])->assertStatus(409);
});

it('el código de cierre termina el trabajo, libera el pago, da puntos y crea el recibo', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $s = solicitudDe($ana, $andres);
    $codigo = como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'nequi'])->json('pago.codigo_cierre');
    $malo = $codigo === '1111' ? '2222' : '1111';

    como($this, $andres)->postJson("/api/solicitudes/{$s->id}/codigo-cierre", ['codigo' => $malo])->assertStatus(422)->assertJsonPath('mensaje', 'El código no coincide. Te quedan 4 intentos.');
    como($this, $andres)->postJson("/api/solicitudes/{$s->id}/codigo-cierre", ['codigo' => $codigo])->assertOk();

    expect($s->fresh())->estado->toBe('completada')->confirmacion_cliente->toBe('aceptado')
        ->and(Pago::first()->estado)->toBe('liberado')
        ->and(Puntos::saldo($ana->id))->toBe(38)
        ->and(Factura::first())->consecutivo->toBe(1)->total->toBe(38000)->estado->toBe('pagada');
});

it('bloquea el código después de cinco intentos', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $s = solicitudDe($ana, $andres);
    $codigo = como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse'])->json('pago.codigo_cierre');
    $malo = $codigo === '1111' ? '2222' : '1111';
    foreach (range(1, 5) as $i) {
        como($this, $andres)->postJson("/api/solicitudes/{$s->id}/codigo-cierre", ['codigo' => $malo])->assertStatus(422);
    }
    como($this, $andres)->postJson("/api/solicitudes/{$s->id}/codigo-cierre", ['codigo' => $codigo])->assertStatus(422);
    expect(Pago::first()->estado)->toBe('retenido');
});

it('la comisión baja cuando el mismo cliente vuelve', function () {
    [$ana, $andres] = [persona(1), persona(2, 'Andrés', 'impulso')];
    $porcentajes = [];
    foreach (range(1, 4) as $i) {
        $s = solicitudDe($ana, $andres);
        $porcentajes[] = (float) como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse'])->json('pago.porcentaje_comision');
    }
    expect($porcentajes)->toBe([8.0, 6.0, 4.0, 4.0]);
});

it('cancelar reembolsa y devuelve los puntos usados', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    Puntos::mover($ana->id, 240, 'Prueba');
    $s = solicitudDe($ana, $andres);
    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse', 'usar_puntos' => true])->assertJsonPath('pago.descuento_puntos', 2400);
    expect(Puntos::saldo($ana->id))->toBe(0);
    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/cancelar")->assertOk();
    expect(Pago::first()->estado)->toBe('reembolsado')->and(Puntos::saldo($ana->id))->toBe(240);
});

it('la decisión de una disputa libera o reembolsa', function (string $resolucion, string $esperado) {
    [$ana, $andres, $admin] = [persona(1), persona(2), persona(3)];
    $s = solicitudDe($ana, $andres);
    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse']);
    $s->fresh()->update(['estado' => 'completada', 'confirmacion_cliente' => 'rechazado', 'estado_disputa' => 'pendiente_admin']);
    como($this, $admin)->postJson("/api/admin/disputas/{$s->id}/resolver", ['resolucion' => $resolucion])->assertOk();
    expect(Pago::first()->estado)->toBe($esperado);
})->with([['aprobado', 'liberado'], ['rechazado', 'reembolsado']]);

it('nadie más puede pagar ni cerrar una solicitud ajena', function () {
    [$ana, $andres, $otro] = [persona(1), persona(2), persona(2, 'Otro')];
    $s = solicitudDe($ana, $andres);
    como($this, persona(1))->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse'])->assertNotFound();
    como($this, $otro)->postJson("/api/solicitudes/{$s->id}/codigo-cierre", ['codigo' => '1234'])->assertNotFound();
});

// ---------- Privacidad antes del trato ----------

it('oculta teléfono y dirección hasta que hay un trato', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $s = solicitudDe($ana, $andres);
    como($this, $andres)->getJson('/api/proveedor/solicitudes')->assertJsonPath('0.telefono', null)->assertJsonPath('0.cliente.telefono', null)
        ->assertJsonPath('0.direccion', 'El Cristal')->assertJsonPath('0.latitud', 3.88);
    expect(como($this, $andres)->postJson("/api/solicitudes/{$s->id}/cotizar", ['monto_cotizado' => '40000', 'tiempo_estimado' => '1 hora'])->assertOk()->json('solicitud.telefono'))->toBeNull();
    como($this, $ana)->getJson('/api/cliente/solicitudes')->assertJsonPath('0.telefono', '3124567890')->assertJsonPath('0.proveedor.telefono', null);

    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/aceptar")->assertOk();
    como($this, $andres)->getJson('/api/proveedor/solicitudes')->assertJsonPath('0.telefono', '3124567890')->assertJsonPath('0.direccion', 'Calle 2 #5-40, El Cristal');
});

it('el perfil público no expone correo ni teléfono', function () {
    $andres = persona(2);
    $texto = $this->getJson("/api/proveedores/{$andres->id}")->assertOk()->getContent();
    expect($texto)->not->toContain($andres->email)->not->toContain($andres->telefono);
});

it('detecta datos de contacto y respeta el texto normal', function (string $texto, array $motivos) {
    expect(DetectorContacto::revisar($texto)['motivos'])->toBe($motivos);
})->with([
    ['Llámame al 312 456 7890', ['telefono']], ['Mi whatsapp +57 312-456-7890', ['telefono']],
    ['tres uno dos cuatro cinco seis siete ocho nueve cero', ['telefono']], ['Escríbeme a ana@correo.com', ['correo']],
    ['Mira wa.me/573124567890', ['enlace']], ['Mejor me pagas en efectivo', ['pago_externo']],
    ['El arreglo cuesta $1.250.000 y tarda 3 horas', []], ['Voy el 24/12/2026 a las 10:00', []], ['Necesito 2 grifos de 1/2 pulgada', []],
]);

it('el chat oculta el número antes del trato, avisa al equipo y lo permite después', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $enviar = fn () => como($this, $andres)->postJson('/api/mensajes', ['receptor_id' => $ana->id, 'contenido' => 'Llámame al 312 456 7890'])->assertCreated();
    $enviar()->assertJsonPath('contenido', 'Llámame al •••')->assertJsonPath('contacto_oculto', true);
    expect(AlertaAcuerdo::count())->toBe(1)->and(AlertaAcuerdo::first()->fragmento)->toContain('312 456 7890');
    // Editar un mensaje no sirve para saltarse el control
    como($this, $andres)->patchJson('/api/mensajes/' . Mensaje::first()->id, ['contenido' => 'Es el 3124567890'])->assertJsonPath('contenido', 'Es el •••');

    solicitudDe($ana, $andres, ['estado' => 'aceptada']);
    $enviar()->assertJsonPath('contenido', 'Llámame al 312 456 7890')->assertJsonPath('contacto_oculto', false);
    expect(AlertaAcuerdo::count())->toBe(2);
});

// ---------- Acuerdo justo ----------

it('las medidas suben por pasos, ocultan de las búsquedas y se pueden apelar', function () {
    [$ana, $andres, $admin] = [persona(1), persona(2), persona(3)];
    Mensaje::create(['emisor_id' => $andres->id, 'receptor_id' => $ana->id, 'contenido' => 'Hola', 'tipo' => 'texto']);
    $confirmar = function () use ($ana, $andres, $admin) {
        como($this, $ana)->postJson('/api/acuerdo/reportes', ['usuario_id' => $andres->id, 'detalle' => 'Me pidió pagarle por Nequi sin la app'])->assertCreated();

        return como($this, $admin)->postJson('/api/admin/acuerdo/alertas/' . AlertaAcuerdo::latest('id')->first()->id, ['decision' => 'confirmar'])->assertOk()->json('sancion');
    };
    expect($confirmar()['tipo'])->toBe('aviso');
    $this->getJson('/api/proveedores')->assertJsonCount(1);

    $segunda = $confirmar();
    expect($segunda['tipo'])->toBe('sin_visibilidad');
    $this->getJson('/api/proveedores')->assertJsonCount(0);

    como($this, $andres)->postJson("/api/acuerdo/sanciones/{$segunda['id']}/apelar", ['texto' => 'Fue un malentendido, hablaba del repuesto'])->assertOk();
    como($this, $admin)->postJson("/api/admin/acuerdo/apelaciones/{$segunda['id']}", ['decision' => 'aceptar'])->assertOk();
    $this->getJson('/api/proveedores')->assertJsonCount(1);

    $confirmar();
    expect($confirmar()['tipo'])->toBe('suspension');
    como($this, $ana)->postJson('/api/solicitudes', [
        'proveedor_id' => $andres->id, 'fecha' => today()->addDay()->toDateString(), 'hora' => '10:00', 'direccion' => 'Calle 2 #5-40', 'descripcion' => 'Corte clásico', 'telefono' => '3124567890',
    ])->assertStatus(422);
});

it('los avisos caducan a los seis meses y el plazo para apelar es de cinco días', function () {
    [$andres, $admin] = [persona(2), persona(3)];
    $sancion = Sancion::create(['usuario_id' => $andres->id, 'tipo' => 'aviso', 'caduca_en' => now()->addMonths(6)]);
    como($this, $andres)->getJson('/api/acuerdo')->assertJsonPath('al_dia', false);
    $this->travel(6)->days();
    como($this, $andres)->postJson("/api/acuerdo/sanciones/{$sancion->id}/apelar", ['texto' => 'Quiero que revisen este aviso'])->assertStatus(422);
    $this->travel(6)->months();
    como($this, $andres)->getJson('/api/acuerdo')->assertJsonPath('al_dia', true);
    como($this, $andres)->getJson('/api/admin/acuerdo')->assertForbidden();
    como($this, $admin)->getJson('/api/admin/acuerdo')->assertOk();
});

// ---------- Planes ----------

it('el plan limita servicios y productos, y mejorar amplía el cupo', function () {
    $andres = persona(2);
    foreach (range(1, 5) as $i) {
        como($this, $andres)->postJson('/api/negocio/productos', ['nombre' => "Producto {$i}", 'categoria' => 'Barbería', 'precio' => 5000])->assertCreated();
        como($this, $andres)->postJson('/api/servicios', ['nombre' => "Servicio {$i}", 'categoria' => 'Barbería', 'precio' => '5000'])->assertCreated();
    }
    como($this, $andres)->postJson('/api/negocio/productos', ['nombre' => 'Uno más', 'categoria' => 'Barbería', 'precio' => 5000])->assertStatus(422)->assertJsonValidationErrors('plan');
    como($this, $andres)->postJson('/api/servicios', ['nombre' => 'Uno más', 'categoria' => 'Barbería', 'precio' => '5000'])->assertStatus(422);
    como($this, $andres)->getJson('/api/negocio/inventario')->assertStatus(422);

    como($this, $andres)->postJson('/api/negocio/plan', ['plan' => 'impulso'])->assertOk()->assertJsonPath('plan.clave', 'impulso')->assertJsonPath('suscripcion.es_demo', true);
    como($this, $andres)->postJson('/api/negocio/productos', ['nombre' => 'Uno más', 'categoria' => 'Barbería', 'precio' => 5000])->assertCreated();
    como($this, $andres)->getJson('/api/negocio/inventario')->assertOk();
});

it('volver a Base conserva lo pagado hasta que vence', function () {
    $andres = persona(2, 'Andrés', 'negocio');
    como($this, $andres)->postJson('/api/negocio/plan', ['plan' => 'base'])->assertOk()->assertJsonPath('plan.clave', 'negocio');
    $this->travel(2)->months();
    como($this, $andres)->getJson('/api/negocio/plan')->assertJsonPath('plan.clave', 'base');
});

it('los destacados van primero solo si tienen buena calificación', function () {
    $base = persona(2, 'Base');
    $impulso = persona(2, 'Impulso', 'impulso');
    $malo = persona(2, 'Malo', 'equipo');
    $malo->perfilProveedor->update(['calificacion' => 3.9]);
    $lista = collect($this->getJson('/api/proveedores')->assertOk()->json());
    expect($lista->pluck('id')->all())->toBe([$impulso->id, $base->id, $malo->id])->and($lista->pluck('destacado')->all())->toBe([true, false, false]);
});

// ---------- Tienda, inventario y pedidos ----------

it('comprar descuenta el inventario, y recibirlo libera el pago', function () {
    [$ana, $andres] = [persona(1), persona(2, 'Andrés', 'impulso')];
    $pomada = productoDe($andres);
    $pedido = como($this, $ana)->postJson('/api/pedidos', [
        'items' => [['producto_id' => $pomada->id, 'cantidad' => 2]], 'entrega' => 'domicilio', 'direccion' => 'Calle 2 #5-40', 'metodo_pago' => 'nequi',
    ])->assertCreated()->assertJsonPath('pedido.total', 61000)->assertJsonPath('pedido.pago.comision', 4880)->json('pedido');
    expect($pomada->fresh()->existencias)->toBe(8);

    como($this, $andres)->postJson("/api/pedidos/{$pedido['id']}/avanzar")->assertJsonPath('pedido.estado', 'preparado')->assertJsonMissingPath('pedido.pago.codigo_cierre');
    como($this, $andres)->postJson("/api/pedidos/{$pedido['id']}/avanzar")->assertJsonPath('pedido.estado', 'en_camino');
    como($this, $ana)->postJson("/api/pedidos/{$pedido['id']}/cancelar")->assertStatus(409);
    como($this, $ana)->postJson("/api/pedidos/{$pedido['id']}/entregar")->assertOk()->assertJsonPath('pedido.estado', 'entregado');
    expect(Pago::first()->estado)->toBe('liberado')->and(Factura::first()->total)->toBe(61000);
    como($this, $ana)->postJson("/api/pedidos/{$pedido['id']}/entregar")->assertStatus(409);
});

it('la lista del vendedor cuenta lo vendido sin los pedidos cancelados', function () {
    [$cliente, $proveedor] = [persona(1), persona(2, 'Andrés')];
    $producto = productoDe($proveedor);
    $comprar = fn (int $n) => como($this, $cliente)->postJson('/api/pedidos', [
        'items' => [['producto_id' => $producto->id, 'cantidad' => $n]], 'entrega' => 'recoger', 'telefono' => '3124567890', 'metodo_pago' => 'pse',
    ])->assertCreated()->json('pedido.id');
    $comprar(2);
    como($this, $cliente)->postJson('/api/pedidos/' . $comprar(3) . '/cancelar')->assertOk();

    como($this, $proveedor)->getJson('/api/negocio/productos')->assertOk()->assertJsonPath('0.vendidos', 2);
});

it('no vende más de lo que hay ni mezcla vendedores, y cancelar repone', function () {
    [$ana, $andres, $yurany] = [persona(1), persona(2), persona(2, 'Yurany')];
    $pomada = productoDe($andres, ['existencias' => 2]);
    $esmalte = productoDe($yurany, ['nombre' => 'Esmalte coral']);
    $comprar = fn (array $items) => como($this, $ana)->postJson('/api/pedidos', ['items' => $items, 'entrega' => 'recoger', 'metodo_pago' => 'pse']);

    $comprar([['producto_id' => $pomada->id, 'cantidad' => 3]])->assertStatus(422);
    $comprar([['producto_id' => $pomada->id, 'cantidad' => 1], ['producto_id' => $esmalte->id, 'cantidad' => 1]])->assertStatus(422);
    expect($pomada->fresh()->existencias)->toBe(2);

    $id = $comprar([['producto_id' => $pomada->id, 'cantidad' => 2]])->assertCreated()->json('pedido.id');
    $this->getJson('/api/tienda/productos')->assertJsonPath('1.agotado', true);
    como($this, $ana)->postJson("/api/pedidos/{$id}/cancelar")->assertOk();
    expect($pomada->fresh()->existencias)->toBe(2)->and(Pago::first()->estado)->toBe('reembolsado');
});

it('el vendedor entrega con el código del cliente', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $p = como($this, $ana)->postJson('/api/pedidos', ['items' => [['producto_id' => productoDe($andres)->id, 'cantidad' => 1]], 'entrega' => 'recoger', 'metodo_pago' => 'pse'])->json('pedido');
    como($this, $andres)->postJson("/api/pedidos/{$p['id']}/entregar")->assertStatus(422);
    como($this, $andres)->postJson("/api/pedidos/{$p['id']}/entregar", ['codigo' => $p['pago']['codigo_cierre']])->assertOk();
});

it('los movimientos de inventario cuadran con las existencias', function () {
    $andres = persona(2, 'Andrés', 'impulso');
    $id = como($this, $andres)->postJson('/api/negocio/productos', ['nombre' => 'Aceite de barba', 'categoria' => 'Barbería', 'precio' => 32000, 'costo' => 20000, 'existencias' => 5])->json('producto.id');
    como($this, $andres)->postJson("/api/negocio/inventario/{$id}/movimientos", ['tipo' => 'entrada', 'cantidad' => 20])->assertOk();
    como($this, $andres)->postJson("/api/negocio/inventario/{$id}/movimientos", ['tipo' => 'ajuste', 'cantidad' => -30])->assertStatus(422);
    como($this, $andres)->postJson("/api/negocio/inventario/{$id}/movimientos", ['tipo' => 'ajuste', 'cantidad' => -1])->assertOk();
    como($this, $andres)->getJson('/api/negocio/inventario')->assertJsonPath('productos.0.existencias', 24)->assertJsonPath('valor_bodega', 480000)->assertJsonCount(3, 'movimientos');
    expect((int) Producto::find($id)->movimientos()->sum('cantidad'))->toBe(24);
    como($this, persona(2, 'Otro', 'impulso'))->putJson("/api/negocio/productos/{$id}", ['nombre' => 'Robado', 'categoria' => 'x', 'precio' => 500])->assertNotFound();
});

// ---------- Facturación, clientes y citas ----------

it('una factura manual descuenta inventario, lleva consecutivo propio y al anularla repone', function () {
    $andres = persona(2, 'Andrés', 'negocio');
    $shampoo = productoDe($andres, ['nombre' => 'Shampoo', 'precio' => 26000]);
    $datos = ['cliente_nombre' => 'Hotel Estación', 'items' => [
        ['descripcion' => 'Corte clásico', 'cantidad' => 6, 'precio' => 25000],
        ['descripcion' => 'Shampoo', 'producto_id' => $shampoo->id, 'cantidad' => 2, 'precio' => 26000],
    ]];
    $id = como($this, $andres)->postJson('/api/facturas', $datos)->assertCreated()->assertJsonPath('factura.total', 202000)->assertJsonPath('factura.consecutivo', 1)->json('factura.id');
    como($this, $andres)->postJson('/api/facturas', [...$datos, 'tipo' => 'electronica'])->assertCreated()->assertJsonPath('factura.consecutivo', 2);
    expect($shampoo->fresh()->existencias)->toBe(6);
    como($this, $andres)->patchJson("/api/facturas/{$id}/estado", ['estado' => 'anulada'])->assertOk();
    expect($shampoo->fresh()->existencias)->toBe(8);
    como($this, $andres)->patchJson("/api/facturas/{$id}/estado", ['estado' => 'pagada'])->assertStatus(409);

    como($this, persona(2, 'Impulso', 'impulso'))->postJson('/api/facturas', ['cliente_nombre' => 'Hotel', 'tipo' => 'electronica', 'items' => [$datos['items'][0]]])->assertStatus(422);
    como($this, persona(2, 'Base'))->postJson('/api/facturas', $datos)->assertStatus(422);
});

it('muestra el negocio y escribe una vez por semana a los clientes ausentes', function () {
    [$ana, $andres] = [persona(1), persona(2, 'Andrés', 'negocio')];
    $s = solicitudDe($ana, $andres);
    como($this, $ana)->postJson("/api/solicitudes/{$s->id}/pagar", ['metodo_pago' => 'pse']);
    como($this, $andres)->getJson('/api/negocio/resumen')->assertOk()->assertJsonPath('por_recibir', 35720)->assertJsonPath('clientes', 1);
    Suscripcion::where('usuario_id', $andres->id)->update(['vence_en' => now()->addYear()]);
    $this->travel(40)->days();
    como($this, $andres)->getJson('/api/negocio/clientes')->assertJsonPath('ausentes', 1)->assertJsonPath('clientes.0.total', 38000);
    como($this, $andres)->postJson('/api/negocio/clientes/recordar')->assertJsonPath('enviados', 1);
    como($this, $andres)->postJson('/api/negocio/clientes/recordar')->assertJsonPath('enviados', 0);
});

it('prepara la siguiente cita con el mismo precio, una sola vez', function () {
    [$ana, $andres] = [persona(1), persona(2)];
    $s = solicitudDe($ana, $andres, ['estado' => 'completada']);
    como($this, $ana)->postJson('/api/citas-recurrentes', ['solicitud_id' => $s->id, 'cada_dias' => 15])->assertCreated();
    $this->travel(13)->days();
    $this->artisan('citas:recurrentes')->assertSuccessful();
    $this->artisan('citas:recurrentes')->assertSuccessful();
    $nuevas = SolicitudServicio::where('id', '!=', $s->id)->get();
    expect($nuevas)->toHaveCount(1)->and($nuevas[0])->estado->toBe('cotizado')->monto_cotizado->toBe('38000');
    como($this, $ana)->patchJson('/api/citas-recurrentes/' . CitaRecurrente::first()->id, ['activa' => false])->assertOk();
    $this->travel(30)->days();
    $this->artisan('citas:recurrentes');
    expect(SolicitudServicio::count())->toBe(2);
});

it('el proveedor elige qué ver en la barra inferior y el admin ve los ingresos', function () {
    $andres = persona(2);
    como($this, $andres)->putJson('/api/proveedor/preferencias', ['pestana_inferior' => 'mapa'])->assertOk();
    como($this, $andres)->getJson('/api/auth/mi-perfil')->assertSee('"pestana_inferior":"mapa"', false);
    como($this, $andres)->putJson('/api/proveedor/preferencias', ['pestana_inferior' => 'otra'])->assertStatus(422);
    como($this, persona(3))->getJson('/api/admin/ingresos')->assertOk()->assertJsonCount(6, 'meses')->assertJsonPath('planes.0.proveedores', 1);
    como($this, $andres)->getJson('/api/admin/ingresos')->assertForbidden();
});

it('carga los datos de demostración completos y una sola vez', function () {
    $this->seed(Database\Seeders\DemoSeeder::class);
    $this->seed(Database\Seeders\DemoSeeder::class);
    $andres = Usuario::where('email', 'andres@demo.test')->firstOrFail();
    expect(Usuario::where('email', 'like', '%@demo.test')->count())->toBe(14)
        ->and(Producto::where('existencias', '<', 0)->count())->toBe(0)
        ->and((float) $andres->perfilProveedor->calificacion)->toBeGreaterThan(4.3);
    como($this, $andres)->getJson('/api/negocio/resumen')->assertOk()->assertJsonPath('plan.clave', 'negocio');
    $this->postJson('/api/auth/login', ['email' => 'ana@demo.test', 'password' => Database\Seeders\DemoSeeder::CLAVE])->assertOk()->assertJsonPath('usuario.legal_pendiente', []);
});
