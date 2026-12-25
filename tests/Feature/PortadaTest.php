<?php

use App\Models\PerfilProveedor;
use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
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

/** PNG real de 1x1: la extensión GD no hace falta. */
$png = fn () => UploadedFile::fake()->createWithContent('portada.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$sesion = fn (Usuario $u) => ['Authorization' => 'Bearer ' . JWTAuth::fromUser($u), 'Accept' => 'application/json'];

it('sube, cambia y quita la portada, y no deja fotos viejas en el disco', function () use ($png, $sesion) {
    $h = $sesion($this->proveedor);
    $primera = $this->post('/api/proveedor/portada', ['foto_portada' => $png()], $h)->assertOk()->json('usuario.perfil_proveedor.foto_portada');
    expect($primera)->toStartWith('/storage/portadas/');
    $this->getJson("/api/proveedores/{$this->proveedor->id}")->assertOk()->assertJsonPath('perfil_proveedor.foto_portada', $primera);

    $segunda = $this->post('/api/proveedor/portada', ['foto_portada' => $png()], $h)->assertOk()->json('usuario.perfil_proveedor.foto_portada');
    expect($segunda)->not->toBe($primera);
    expect(Storage::disk('public')->allFiles('portadas'))->toBe([substr($segunda, strlen('/storage/'))]);

    $this->delete('/api/proveedor/portada', [], $h)->assertOk()->assertJsonPath('usuario.perfil_proveedor.foto_portada', null);
    expect(Storage::disk('public')->allFiles('portadas'))->toBe([]);
});

it('rechaza archivos que no son fotos y conserva la portada', function () use ($sesion) {
    $this->post('/api/proveedor/portada', ['foto_portada' => UploadedFile::fake()->create('hoja.pdf', 10, 'application/pdf')], $sesion($this->proveedor))
        ->assertStatus(422)->assertJsonValidationErrors('foto_portada');
});

it('no permite portada a clientes ni guarda su archivo', function () use ($png, $sesion) {
    $this->post('/api/proveedor/portada', ['foto_portada' => $png()], $sesion($this->cliente))->assertForbidden();
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('pide iniciar sesión', function () use ($png) {
    $this->post('/api/proveedor/portada', ['foto_portada' => $png()], ['Accept' => 'application/json'])->assertUnauthorized();
});

it('cambia y quita la foto de perfil sin tocar los demás datos', function () use ($png, $sesion) {
    $h = $sesion($this->proveedor);
    $this->proveedor->perfilProveedor->update(['biografia' => 'Barbero hace 6 años']);
    $foto = $this->post('/api/proveedor/foto-perfil', ['foto_perfil' => $png()], $h)->assertOk()
        ->assertJsonPath('usuario.perfil_proveedor.biografia', 'Barbero hace 6 años')->json('usuario.perfil_proveedor.foto_perfil');
    Storage::disk('public')->assertExists(substr($foto, strlen('/storage/')));
    $this->delete('/api/proveedor/foto-perfil', [], $h)->assertOk()->assertJsonPath('usuario.perfil_proveedor.foto_perfil', null);
    expect(Storage::disk('public')->allFiles())->toBe([]);
});

it('el cliente elige tienda o mapa en la barra inferior', function () use ($sesion) {
    $h = $sesion($this->cliente);
    $this->putJson('/api/cliente/preferencias', ['pestana_inferior' => 'mapa'], $h)->assertOk()->assertJsonPath('usuario.perfil_cliente.pestana_inferior', 'mapa');
    $this->getJson('/api/auth/mi-perfil', $h)->assertSee('"pestana_inferior":"mapa"', false);
    $this->putJson('/api/cliente/preferencias', ['pestana_inferior' => 'negocio'], $h)->assertStatus(422);
});

it('un proveedor no usa las preferencias del cliente', function () use ($sesion) {
    $this->putJson('/api/cliente/preferencias', ['pestana_inferior' => 'mapa'], $sesion($this->proveedor))->assertForbidden();
});
