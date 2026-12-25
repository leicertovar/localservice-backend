<?php

use App\Models\SolicitudServicio;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    config(['services.openrouteservice.clave' => 'clave-de-prueba']);
    foreach ([1 => 'cliente', 2 => 'proveedor'] as $id => $nombre) {
        DB::table('roles')->insertOrIgnore(['id' => $id, 'nombre' => $nombre, 'nombre_mostrar' => ucfirst($nombre)]);
    }
    $crear = fn (int $rol) => Usuario::create([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'email' => uniqid() . '@ejemplo.com', 'telefono' => (string) random_int(3000000000, 3999999999),
        'password' => 'Clave#Segura123', 'rol_id' => $rol, 'esta_aprobado' => true,
    ]);
    $this->cliente = $crear(1);
    $this->proveedor = $crear(2);
    $this->otro = $crear(2);
    $this->solicitud = SolicitudServicio::create([
        'cliente_id' => $this->cliente->id, 'proveedor_id' => $this->proveedor->id, 'fecha' => now()->toDateString(), 'hora' => '10:00',
        'direccion' => 'Calle 2 #5-40, El Cristal', 'descripcion' => 'Fuga', 'telefono' => '3001112233',
        'estado' => 'aceptada', 'latitud' => 3.8901, 'longitud' => -77.0301,
    ]);
    $this->pedir = fn (Usuario $u, array $datos = ['latitud' => 3.88, 'longitud' => -77.07]) => $this->postJson(
        "/api/solicitudes/{$this->solicitud->id}/ruta",
        $datos,
        ['Authorization' => 'Bearer ' . JWTAuth::fromUser($u)]
    );
});

$respuesta = ['type' => 'FeatureCollection', 'features' => [[
    'type' => 'Feature',
    'geometry' => ['type' => 'LineString', 'coordinates' => [[-77.07, 3.88], [-77.05, 3.88], [-77.0301, 3.8901]]],
    'properties' => [
        'summary' => ['distance' => 5200.4, 'duration' => 610.2],
        'segments' => [['distance' => 5200.4, 'duration' => 610.2, 'steps' => [
            ['distance' => 2200.0, 'duration' => 260.0, 'type' => 11, 'instruction' => 'Camina hacia el este en Calle 6, 40', 'name' => 'Calle 6, 40', 'way_points' => [0, 1]],
            ['distance' => 3000.4, 'duration' => 350.2, 'type' => 0, 'instruction' => 'Gire a la izquierda', 'name' => '-', 'way_points' => [1, 2]],
            ['distance' => 0.0, 'duration' => 0.0, 'type' => 10, 'instruction' => 'Llega a tu destino', 'name' => '-', 'way_points' => [2, 2]],
        ]]],
    ],
]]];

it('devuelve el camino, el tiempo y las indicaciones en español', function () use ($respuesta) {
    Http::fake(['*' => Http::response($respuesta)]);
    ($this->pedir)($this->proveedor)->assertOk()
        ->assertJsonPath('distancia_m', 5200.4)
        ->assertJsonPath('duracion_s', 610.2)
        ->assertJsonPath('linea.0', [3.88, -77.07])
        ->assertJsonPath('pasos.0.texto', 'Avanza por Calle 6')
        ->assertJsonPath('pasos.1.texto', 'Gira a la izquierda')
        ->assertJsonPath('pasos.2.texto', 'Llegas a tu destino')
        ->assertJsonPath('pasos.1.desde', 1)
        ->assertJsonCount(3, 'pasos')
        ->assertDontSee('clave-de-prueba');

    Http::assertSent(fn ($r) => $r->url() === 'https://api.heigit.org/openrouteservice/v2/directions/driving-car/geojson'
        && $r->hasHeader('Authorization', 'clave-de-prueba')
        && str_contains($r->header('Accept')[0], 'application/geo+json')
        && $r['language'] === 'es'
        && $r['coordinates'] === [[-77.07, 3.88], [-77.0301, 3.8901]]);
});

it('solo la puede pedir el proveedor de esa solicitud', function () {
    Http::fake();
    ($this->pedir)($this->otro)->assertNotFound();
    ($this->pedir)($this->cliente)->assertNotFound();
    Http::assertNothingSent();
});

it('exige iniciar sesión', function () {
    $this->postJson("/api/solicitudes/{$this->solicitud->id}/ruta", ['latitud' => 1, 'longitud' => 1])->assertUnauthorized();
});

it('no revela el punto del cliente si el servicio no está aceptado', function (string $estado) {
    Http::fake();
    $this->solicitud->forceFill(['estado' => $estado])->save();
    ($this->pedir)($this->proveedor)->assertStatus(409);
    Http::assertNothingSent();
})->with(['pendiente', 'cotizado', 'completada', 'cancelada']);

it('avisa si el cliente no marcó el punto', function () {
    Http::fake();
    $this->solicitud->forceFill(['latitud' => null, 'longitud' => null])->save();
    ($this->pedir)($this->proveedor)->assertStatus(422)->assertJsonPath('mensaje', 'El cliente no marcó el punto en el mapa.');
});

it('exige una ubicación válida', function () {
    ($this->pedir)($this->proveedor, ['latitud' => 200])->assertStatus(422)->assertJsonValidationErrors(['latitud', 'longitud']);
});

it('explica los fallos del servicio de rutas', function (int $http, int $codigo, int $esperado) {
    Http::fake(['*' => Http::response(['error' => ['code' => $codigo, 'message' => 'x']], $http)]);
    ($this->pedir)($this->proveedor)->assertStatus($esperado)->assertJsonStructure(['mensaje']);
})->with([[404, 2010, 422], [404, 2009, 422], [403, 0, 503], [429, 0, 503], [500, 2099, 503]]);

it('sin clave configurada no llama al servicio', function () {
    Http::fake();
    config(['services.openrouteservice.clave' => null]);
    ($this->pedir)($this->proveedor)->assertStatus(503);
    Http::assertNothingSent();
});
