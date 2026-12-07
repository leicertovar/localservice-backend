<?php

use App\Jobs\EvaluarProveedorConIA;
use App\Mail\ProveedorAprobadoMail;
use App\Mail\ProveedorNoVerificadoMail;
use App\Models\EvaluacionIA;
use App\Models\PerfilProveedor;
use App\Models\Usuario;
use App\Models\VerificacionProveedor;
use App\Services\DocumentosCifrados;
use App\Services\VerificacionIA\AgenteVerificacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

const URL_GEMINI = 'generativelanguage.googleapis.com/*';

/** Respuesta de generateContent con el JSON del análisis. */
function respuestaGemini(array $analisis, string $fin = 'STOP'): array
{
    return [
        'candidates' => [['content' => ['parts' => [['text' => json_encode($analisis)]]], 'finishReason' => $fin]],
        'usageMetadata' => ['promptTokenCount' => 3200, 'candidatesTokenCount' => 250],
        'modelVersion' => 'gemini-prueba',
    ];
}

/** Análisis de unos documentos auténticos y consistentes con el registro. */
function analisisBueno(array $cambios = []): array
{
    return array_replace_recursive([
        'cedula' => [
            'es_cedula_colombiana' => true, 'tipo' => 'digital', 'frente_y_reverso_coinciden' => true, 'legible' => true,
            'nombres' => 'EDGAR STIVEN', 'apellidos' => 'GARCIA ARAGON', 'numero' => '1023456789',
            'fecha_nacimiento' => '1999-04-12', 'senales_alteracion' => [],
        ],
        'rut' => ['presente' => true, 'es_rut_dian' => true, 'nombre' => 'EDGAR STIVEN GARCIA ARAGON', 'nit' => '1023456789', 'coincide_con_cedula' => true],
        'diploma' => [
            'presente' => true, 'es_diploma_o_certificacion' => true, 'nombre' => 'EDGAR STIVEN GARCIA ARAGON',
            'institucion' => 'SENA', 'titulo' => 'Técnico en instalaciones hidráulicas', 'coincide_con_cedula' => true, 'relacion_categoria' => 'alta',
        ],
        'puntuacion_modelo' => 95,
        'recomendacion' => 'verificado',
        'motivos' => [],
    ], $cambios);
}

/** Proveedor recién registrado con sus 4 documentos cifrados. */
function proveedorRegistrado(bool $autorizaIa = true): VerificacionProveedor
{
    DB::table('roles')->insertOrIgnore(['id' => 2, 'nombre' => 'proveedor', 'nombre_mostrar' => 'Proveedor']);
    $usuario = Usuario::create([
        'nombre' => 'Edgar Stiven', 'apellido' => 'Garcia', 'email' => 'prov' . uniqid() . '@ejemplo.com',
        'password' => 'Clave#Segura123', 'rol_id' => 2, 'esta_aprobado' => false,
    ]);
    PerfilProveedor::create(['usuario_id' => $usuario->id, 'categoria_servicio' => 'Plomería']);
    foreach (['cedula_frente', 'cedula_reverso', 'rut', 'diploma'] as $tipo) {
        DocumentosCifrados::guardarContenido("imagen $tipo " . uniqid(), 'image/jpeg', null, $usuario->id, $tipo);
    }

    return VerificacionProveedor::create([
        'usuario_id' => $usuario->id,
        'estado' => VerificacionProveedor::REVISION_MANUAL,
        'numero_documento' => '1023456789',
        'numero_documento_hash' => VerificacionProveedor::huellaNumero('1023456789' . uniqid()),
        'nombre_registro' => 'Edgar Stiven Garcia',
        'metodo_extraccion' => 'mrz',
        'datos_extraidos' => ['numero' => '1023456789', 'nombres' => 'EDGAR STIVEN', 'apellidos' => 'GARCIA ARAGON'],
        'autoriza_ia' => $autorizaIa,
    ]);
}

function evaluarConJob(VerificacionProveedor $verificacion): VerificacionProveedor
{
    (new EvaluarProveedorConIA($verificacion->id))->handle(app(AgenteVerificacion::class));
    return $verificacion->fresh();
}

beforeEach(function () {
    Storage::fake('local');
    Mail::fake();
    config([
        'services.gemini.claves' => ['clave-uno', 'clave-dos'],
        'services.gemini.modelo' => 'gemini-prueba',
        'services.gemini.respaldos' => ['gemini-respaldo'],
        'services.verificacion.modo' => 'automatico',
        'services.verificacion.rechazo_automatico' => false,
    ]);
});

it('verifica sola a un proveedor con documentos consistentes (modo automático)', function () {
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::VERIFICADO)
        ->and($v->decision)->toBe('automatica')
        ->and($v->puntuacion_ia)->toBeGreaterThanOrEqual(85)
        ->and($v->usuario->esta_aprobado)->toBeTrue()
        ->and($v->usuario->perfilProveedor->esta_verificado)->toBeTrue();
    Mail::assertQueued(ProveedorAprobadoMail::class);

    $evaluacion = EvaluacionIA::firstWhere('verificacion_id', $v->id);
    expect($evaluacion->tokens_entrada)->toBe(3200)
        ->and($evaluacion->clave)->toBeIn([1, 2])
        ->and($evaluacion->respuesta['cedula']['numero'])->toBe('1023456789')
        // La respuesta se guarda cifrada
        ->and(DB::table('evaluaciones_ia')->value('respuesta'))->not->toContain('1023456789');
});

it('en modo sombra solo registra lo que habría decidido', function () {
    config(['services.verificacion.modo' => 'sombra']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::REVISION_MANUAL)
        ->and($v->recomendacion_ia)->toBe(VerificacionProveedor::VERIFICADO)
        ->and($v->usuario->esta_aprobado)->toBeFalse();
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('manda a revisión manual si el número no coincide, con el motivo', function () {
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno(['cedula' => ['numero' => '1099999999']])))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::REVISION_MANUAL)
        ->and(collect($v->motivos)->pluck('codigo'))->toContain('numero_no_coincide', 'lectura_telefono_distinta')
        ->and($v->usuario->esta_aprobado)->toBeFalse();
});

it('una alteración grave impide la aprobación aunque el modelo puntúe alto', function () {
    $analisis = analisisBueno(['cedula' => ['senales_alteracion' => [['descripcion' => 'Foto de una pantalla', 'gravedad' => 'alta']]]]);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini($analisis))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::REVISION_MANUAL)
        ->and($v->motivos[0]['gravedad'])->toBe('alta');
});

it('si no es una cédula propone rechazo, pero sin rechazo automático va a revisión manual', function () {
    $analisis = analisisBueno(['cedula' => ['es_cedula_colombiana' => false], 'puntuacion_modelo' => 5, 'recomendacion' => 'rechazado']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini($analisis))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->recomendacion_ia)->toBe(VerificacionProveedor::RECHAZADO)
        ->and($v->estado)->toBe(VerificacionProveedor::REVISION_MANUAL);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('con rechazo automático bloquea la cuenta sin eliminarla', function () {
    config(['services.verificacion.rechazo_automatico' => true]);
    $analisis = analisisBueno(['cedula' => ['es_cedula_colombiana' => false], 'puntuacion_modelo' => 5, 'recomendacion' => 'rechazado']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini($analisis))]);
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::RECHAZADO)
        ->and(Usuario::find($v->usuario_id))->not->toBeNull()
        ->and($v->usuario->esta_aprobado)->toBeFalse();
    Mail::assertQueued(ProveedorNoVerificadoMail::class);
});

it('rota entre las dos claves', function () {
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    evaluarConJob(proveedorRegistrado());
    evaluarConJob(proveedorRegistrado());

    $claves = collect(Http::recorded())->map(fn ($par) => $par[0]->header('x-goog-api-key')[0])->all();
    expect($claves)->toHaveCount(2)->and($claves[0])->not->toBe($claves[1]);
});

it('si una clave se queda sin cuota usa la otra', function () {
    // El turno empieza por la clave 1 (la que no tiene cuota)
    \Illuminate\Support\Facades\Cache::forever('gemini:turno', 1);
    Http::fake(function (Request $request) {
        return $request->header('x-goog-api-key')[0] === 'clave-uno'
            ? Http::response(['error' => ['message' => 'Quota exceeded']], 429)
            : Http::response(respuestaGemini(analisisBueno()));
    });
    $v = evaluarConJob(proveedorRegistrado());

    expect($v->estado)->toBe(VerificacionProveedor::VERIFICADO)
        ->and(EvaluacionIA::where('verificacion_id', $v->id)->value('clave'))->toBe(2);
    expect(collect(Http::recorded())->map(fn ($par) => $par[0]->header('x-goog-api-key')[0])->all())
        ->toBe(['clave-uno', 'clave-dos']);
});

it('si el modelo principal está saturado usa el de respaldo, sin pausar la clave', function () {
    Http::fake(fn (Request $request) => str_contains($request->url(), 'gemini-prueba:')
        ? Http::response(['error' => ['message' => 'high demand']], 503)
        : Http::response(respuestaGemini(analisisBueno())));
    $v = evaluarConJob(proveedorRegistrado());

    $urls = collect(Http::recorded())->map(fn ($par) => $par[0]->url());
    expect($v->estado)->toBe(VerificacionProveedor::VERIFICADO)
        ->and($urls)->toHaveCount(2)
        ->and($urls[0])->toContain('gemini-prueba:')
        ->and($urls[1])->toContain('gemini-respaldo:')
        ->and(\Illuminate\Support\Facades\Cache::get('gemini:pausa:' . substr(hash('sha256', 'clave-uno'), 0, 16)))->toBeNull()
        ->and(\Illuminate\Support\Facades\Cache::get('gemini:pausa:' . substr(hash('sha256', 'clave-dos'), 0, 16)))->toBeNull();
});

it('si la IA falla, el caso pasa a revisión manual y no queda atascado', function (array|int $respuesta) {
    Http::fake([URL_GEMINI => is_int($respuesta) ? Http::response(['error' => ['message' => 'falla']], $respuesta) : Http::response($respuesta)]);
    $verificacion = proveedorRegistrado();
    $verificacion->update(['estado' => VerificacionProveedor::PENDIENTE]);
    $v = evaluarConJob($verificacion);

    expect($v->estado)->toBe(VerificacionProveedor::REVISION_MANUAL)
        ->and($v->motivos[0]['codigo'])->toBe('ia_no_disponible')
        ->and($v->error_ia)->not->toBeNull()
        ->and($v->intentos_ia)->toBe(1);
})->with([
    'servidor caído' => [503],
    'petición inválida' => [400],
    'contenido bloqueado' => [respuestaGemini(analisisBueno(), 'SAFETY')],
    'JSON inválido' => [['candidates' => [['content' => ['parts' => [['text' => 'no es json']]], 'finishReason' => 'STOP']]]],
]);

it('no llama a Gemini sin la autorización del proveedor', function () {
    Http::fake();
    $v = evaluarConJob(proveedorRegistrado(autorizaIa: false));

    Http::assertNothingSent();
    expect($v->evaluado_ia_en)->toBeNull();
});

it('no cambia una verificación que el administrador ya decidió', function () {
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    $verificacion = proveedorRegistrado();
    $verificacion->decidir(VerificacionProveedor::RECHAZADO, 'admin', null, 'Documento vencido');
    $v = evaluarConJob($verificacion);

    expect($v->estado)->toBe(VerificacionProveedor::RECHAZADO)
        ->and($v->recomendacion_ia)->toBe(VerificacionProveedor::VERIFICADO);
    Mail::assertNothingQueued();
    Mail::assertNothingSent();
});

it('envía los documentos sin dar al modelo los datos del registro', function () {
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    evaluarConJob(proveedorRegistrado());

    Http::assertSent(function (Request $request) {
        $cuerpo = $request->data();
        $partes = $cuerpo['contents'][0]['parts'];
        $texto = json_encode(array_column($partes, 'text'));
        return str_contains($request->url(), 'gemini-prueba:generateContent')
            && count(array_filter($partes, fn ($p) => isset($p['inline_data']))) === 4
            && $cuerpo['generationConfig']['temperature'] === 0
            && !str_contains($texto, '1023456789')
            && !str_contains($texto, 'Edgar');
    });
});

// ---------- Panel del administrador y estado para la app ----------

function tokenAdmin(): string
{
    DB::table('roles')->insertOrIgnore(['id' => 3, 'nombre' => 'administrador', 'nombre_mostrar' => 'Administrador']);
    $admin = Usuario::create([
        'nombre' => 'Admin', 'email' => 'admin' . uniqid() . '@ejemplo.com',
        'password' => 'Clave#Segura123', 'rol_id' => 3, 'esta_aprobado' => true,
    ]);
    return \Tymon\JWTAuth\Facades\JWTAuth::fromUser($admin);
}

it('lista los casos en revisión manual con puntaje, motivos y la comparación registro / teléfono / IA', function () {
    config(['services.verificacion.modo' => 'sombra']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno(['cedula' => ['numero' => '1099999999']])))]);
    $v = evaluarConJob(proveedorRegistrado());
    // Como en el registro real, el perfil apunta al documento cifrado
    $frente = \App\Models\DocumentoVerificacion::where('usuario_id', $v->usuario_id)->where('tipo', 'cedula_frente')->first();
    $v->usuario->perfilProveedor->update(['doc_cedula' => 'cifrado:' . $frente->id]);

    $r = $this->withToken(tokenAdmin())->getJson('/api/auth/admin/verificaciones?estado=revision_manual')->assertOk();

    expect($r->json('modo'))->toBe('sombra')
        ->and($r->json('conteos.revision_manual'))->toBe(1);
    $caso = $r->json('verificaciones.0');
    expect($caso['id'])->toBe($v->id)
        ->and($caso['puntuacion_ia'])->not->toBeNull()
        ->and($caso['motivos'])->not->toBeEmpty()
        ->and($caso['comparacion']['registro']['numero'])->toBe('1023456789')
        ->and($caso['comparacion']['telefono']['numero'])->toBe('1023456789')
        ->and($caso['comparacion']['ia']['numero'])->toBe('1099999999')
        ->and($caso['documentos']['cedula_frente'])->not->toBeNull();
});

it('solo el administrador ve las verificaciones', function () {
    $v = proveedorRegistrado();
    $this->withToken(\Tymon\JWTAuth\Facades\JWTAuth::fromUser($v->usuario))
        ->getJson('/api/auth/admin/verificaciones')->assertForbidden();
});

it('vuelve a evaluar un caso y respeta la falta de autorización', function () {
    config(['services.verificacion.modo' => 'sombra']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    $token = tokenAdmin();

    $v = proveedorRegistrado();
    $this->withToken($token)->postJson("/api/auth/admin/verificaciones/{$v->id}/reevaluar")->assertStatus(202);
    expect(EvaluacionIA::where('verificacion_id', $v->id)->count())->toBe(1);

    $sinIa = proveedorRegistrado(false);
    $this->withToken($token)->postJson("/api/auth/admin/verificaciones/{$sinIa->id}/reevaluar")->assertStatus(422);
});

it('mide el acuerdo entre la IA y el administrador, también cuando rechaza y elimina', function () {
    config(['services.verificacion.modo' => 'sombra']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno()))]);
    $token = tokenAdmin();

    $aprobado = evaluarConJob(proveedorRegistrado());
    $rechazado = evaluarConJob(proveedorRegistrado());
    $this->withToken($token)->postJson("/api/auth/admin/aprobar-proveedor/{$aprobado->usuario_id}")->assertOk();
    $this->withToken($token)->postJson("/api/auth/admin/rechazar-proveedor/{$rechazado->usuario_id}", ['nota' => 'Prueba'])->assertOk();

    $acuerdo = $this->withToken($token)->getJson('/api/auth/admin/verificaciones')->json('acuerdo');
    expect($acuerdo['total'])->toBe(2)
        ->and($acuerdo['porcentaje'])->toEqual(50)
        ->and($acuerdo['aprobados']['porcentaje'])->toEqual(100)
        ->and($acuerdo['rechazados']['porcentaje'])->toEqual(0);
});

it('la app consulta el estado con el enlace firmado y nada más', function () {
    $v = proveedorRegistrado();
    $url = $v->urlEstado();

    $this->getJson($url)->assertOk()
        ->assertJson(['estado' => 'revision_manual', 'puede_iniciar_sesion' => false])
        ->assertJsonMissingPath('usuario');
    $this->getJson("/api/verificacion/estado/{$v->id}")->assertForbidden();
    $this->getJson(str_replace("/estado/{$v->id}", '/estado/' . ($v->id + 1), $url))->assertForbidden();
});

it('el login de un proveedor no aprobado devuelve el enlace de su estado', function () {
    $v = proveedorRegistrado();
    $r = $this->postJson('/api/auth/login', ['email' => $v->usuario->email, 'password' => 'Clave#Segura123'])->assertForbidden();

    expect($r->json('verificacion.estado'))->toBe('revision_manual');
    $this->getJson($r->json('verificacion.url_estado'))->assertOk();
});

it('el estado para la app trae el puntaje y comprobaciones generales tras la evaluación', function () {
    config(['services.verificacion.modo' => 'sombra']);
    Http::fake([URL_GEMINI => Http::response(respuestaGemini(analisisBueno(['cedula' => ['numero' => '1099999999']])))]);
    $v = evaluarConJob(proveedorRegistrado());

    $r = $this->getJson($v->urlEstado())->assertOk();
    expect($r->json('puntuacion'))->toBeInt()
        ->and($r->json('comprobaciones'))->toHaveCount(4)
        ->and(collect($r->json('comprobaciones'))->firstWhere('texto', 'Datos coinciden con el registro')['ok'])->toBeFalse()
        ->and(collect($r->json('comprobaciones'))->firstWhere('texto', 'Sin registros duplicados')['ok'])->toBeTrue()
        ->and($r->json())->not->toHaveKey('motivos');
});
