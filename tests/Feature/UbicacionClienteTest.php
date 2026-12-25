<?php

use App\Models\PerfilProveedor;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    foreach ([1 => 'cliente', 2 => 'proveedor'] as $id => $nombre) {
        DB::table('roles')->insertOrIgnore(['id' => $id, 'nombre' => $nombre, 'nombre_mostrar' => ucfirst($nombre)]);
    }
    $crear = fn (int $rol) => Usuario::create([
        'nombre' => 'Ana', 'apellido' => 'Prueba', 'email' => uniqid() . '@ejemplo.com', 'telefono' => (string) random_int(3000000000, 3999999999),
        'password' => 'Clave#Segura123', 'rol_id' => $rol, 'esta_aprobado' => true,
    ]);
    $this->cliente = $crear(1);
    $this->proveedor = $crear(2);
    PerfilProveedor::create(['usuario_id' => $this->proveedor->id, 'categoria_servicio' => 'Barbería']);
});

$sesion = fn (Usuario $u) => ['Authorization' => 'Bearer ' . JWTAuth::fromUser($u), 'Accept' => 'application/json'];
$cali = ['modo' => 'manual', 'ciudad' => 'Cali, Valle del Cauca', 'latitud' => 3.4516, 'longitud' => -76.532];

it('guarda el punto que marcó el cliente y lo devuelve en su perfil', function () use ($sesion, $cali) {
    $h = $sesion($this->cliente);
    $this->putJson('/api/cliente/ubicacion', $cali, $h)->assertOk()
        ->assertJsonPath('usuario.perfil_cliente.ubicacion_modo', 'manual')
        ->assertJsonPath('usuario.perfil_cliente.latitud', 3.4516);
    $perfil = $this->cliente->perfilCliente()->first();
    expect($perfil->ciudad)->toBe('Cali, Valle del Cauca')->and($perfil->longitud)->toBe(-76.532);
});

it('con GPS guarda la ciudad pero nunca las coordenadas', function () use ($sesion, $cali) {
    $h = $sesion($this->cliente);
    $this->putJson('/api/cliente/ubicacion', $cali, $h)->assertOk();
    $this->putJson('/api/cliente/ubicacion', [...$cali, 'modo' => 'gps'], $h)->assertOk();
    $perfil = $this->cliente->perfilCliente()->first();
    expect($perfil->ubicacion_modo)->toBe('gps')->and($perfil->latitud)->toBeNull()->and($perfil->longitud)->toBeNull();
    $this->putJson('/api/cliente/ubicacion', ['modo' => 'gps'], $h)->assertOk();
});

it('la ubicación manual exige ciudad y punto', function () use ($sesion) {
    $this->putJson('/api/cliente/ubicacion', ['modo' => 'manual'], $sesion($this->cliente))
        ->assertStatus(422)->assertJsonValidationErrors(['ciudad', 'latitud', 'longitud']);
});

it('editar los datos no borra la ciudad elegida', function () use ($sesion, $cali) {
    $h = $sesion($this->cliente);
    $this->putJson('/api/cliente/ubicacion', $cali, $h)->assertOk();
    $this->putJson('/api/cliente/perfil', ['nombre' => 'Ana', 'email' => $this->cliente->email], $h)->assertOk()
        ->assertJsonPath('usuario.perfil_cliente.ciudad', 'Cali, Valle del Cauca');
});

it('al eliminar la cuenta se borra la ubicación', function () use ($sesion, $cali) {
    $h = $sesion($this->cliente);
    $this->putJson('/api/cliente/ubicacion', $cali, $h)->assertOk();
    $this->deleteJson('/api/auth/mi-cuenta', ['password' => 'Clave#Segura123', 'confirmacion' => 'ELIMINAR'], $h)->assertOk();
    $perfil = DB::table('perfiles_cliente')->where('usuario_id', $this->cliente->id)->first();
    expect($perfil->latitud)->toBeNull()->and($perfil->ubicacion_modo)->toBeNull()->and($perfil->ciudad)->toBeNull();
});

it('un proveedor no tiene ubicación de cliente', function () use ($sesion, $cali) {
    $this->putJson('/api/cliente/ubicacion', $cali, $sesion($this->proveedor))->assertForbidden();
});
