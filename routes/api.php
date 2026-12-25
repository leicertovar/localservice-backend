<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ResenaController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\MensajeController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CuentaController;
use App\Http\Controllers\SesionMovilController;
use App\Http\Controllers\AcuerdoController;
use App\Http\Controllers\CitaRecurrenteController;
use App\Http\Controllers\FacturaController;
use App\Http\Controllers\NegocioController;
use App\Http\Controllers\PagoController;
use App\Http\Controllers\PedidoController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\ProductoController;

// Ruta básica para verificar el funcionamiento de la API
Route::get('/prueba', function () {
    return response()->json([
        'mensaje' => 'API de LocalService funcionando correctamente en español.'
    ]);
});

// Grupo de endpoints de autenticación y perfiles
Route::group([
    'prefix' => 'auth'
], function () {

    // Rutas de registro y acceso públicas
    Route::post('/registro',             [AuthController::class, 'registrar'])->name('auth.registro');
    Route::post('/login',                [AuthController::class, 'iniciarSesion'])->name('auth.login');
    Route::post('/google',               [AuthController::class, 'iniciarSesionGoogle'])
        ->middleware('throttle:10,1,login-google');
    Route::post('/refrescar',            [AuthController::class, 'refrescarToken'])->name('auth.refrescar');

    // "Recuérdame" de la app móvil: tokens de refresco rotativos (30 días, máximo 120)
    Route::post('/movil/refrescar',     [SesionMovilController::class, 'refrescar'])->middleware('throttle:30,1,movil-refrescar');
    Route::post('/movil/cerrar-sesion', [SesionMovilController::class, 'cerrar'])->middleware('throttle:30,1,movil-cerrar');
    Route::post('/recuperar-password',   [AuthController::class, 'solicitarRecuperacionPassword']);
    Route::post('/restablecer-password', [AuthController::class, 'restablecerPassword']);

    // Recuperación con código de 6 dígitos (app móvil). Cada ruta tiene su propio contador por IP
    // (el tercer parámetro de throttle es el prefijo): 3 envíos y 10 verificaciones por minuto.
    // Además, cada código admite solo 5 intentos (ver AuthController::MAX_INTENTOS_CODIGO).
    Route::post('/recuperar-password/codigo', [AuthController::class, 'solicitarCodigoRecuperacion'])
        ->middleware('throttle:3,1,recuperar-codigo');
    Route::post('/recuperar-password/verificar-codigo', [AuthController::class, 'verificarCodigoRecuperacion'])
        ->middleware('throttle:10,1,verificar-codigo');

    // Rutas protegidas bajo el middleware de JWT (auth:api)
    Route::middleware('auth:api')->group(function () {

        // Rutas de sesión del usuario
        Route::post('/cerrar-sesion', [AuthController::class, 'cerrarSesion']);
        Route::get('/mi-perfil',      [AuthController::class, 'obtenerUsuarioAutenticado']);
        Route::post('/movil/sesion',  [SesionMovilController::class, 'crear'])->middleware('throttle:10,1,movil-sesion');

        // Gestión de la propia cuenta (app móvil)
        Route::post('/cambiar-password',   [CuentaController::class, 'cambiarPassword'])->middleware('throttle:10,1,cambiar-password');
        Route::post('/desactivar-cuenta',  [CuentaController::class, 'desactivarCuenta'])->middleware('throttle:10,1,cuenta');
        Route::delete('/mi-cuenta',        [CuentaController::class, 'eliminarCuenta'])->middleware('throttle:10,1,cuenta');

        // Rutas Administrativas de control de calidad y aprobación
        Route::get('/admin/proveedores-pendientes',  [AuthController::class, 'obtenerProveedoresPendientes']);
        Route::post('/admin/aprobar-proveedor/{id}', [AuthController::class, 'aprobarProveedor']);
        Route::get('/admin/usuarios',                [AuthController::class, 'obtenerUsuarios']);
        Route::delete('/admin/usuarios/{id}',        [AuthController::class, 'eliminarUsuario']);
        // Rechazar verificación y eliminar solicitud de proveedor
        Route::post('/admin/rechazar-proveedor/{id}', [AuthController::class, 'rechazarProveedor']);
        // Verificación con el agente de IA: casos por estado y volver a evaluar
        Route::get('/admin/verificaciones', [\App\Http\Controllers\AdminVerificacionController::class, 'listar']);
        Route::post('/admin/verificaciones/{id}/reevaluar', [\App\Http\Controllers\AdminVerificacionController::class, 'reevaluar'])
            ->middleware('throttle:20,1');
        Route::get('/admin/estadisticas',            [AuthController::class, 'obtenerEstadisticas']);
        Route::get('/admin/proveedor/{id}/documento', [AuthController::class, 'verDocumentoProveedor']);
    });
    
});

// Rutas públicas para ver listado y detalles de proveedores
Route::get('/proveedores', [\App\Http\Controllers\ProveedorController::class, 'listarProveedores']);
Route::get('/proveedores/{id}', [\App\Http\Controllers\ProveedorController::class, 'obtenerPerfilProveedor']);
Route::get('/proveedores/{id}/resenas', [ResenaController::class, 'listarResenas']);

// Planes y tienda (públicos)
Route::get('/planes', [PlanController::class, 'listar']);
Route::get('/tienda/productos', [ProductoController::class, 'tienda']);
Route::get('/tienda/productos/{id}', [ProductoController::class, 'detalle'])->whereNumber('id');

// Rutas protegidas para la gestión de perfil de proveedor, servicios y agenda/reservas
Route::middleware('auth:api')->group(function () {
    // Actualizar perfil (PUT para JSON, POST para form-data con foto)
    Route::put('/proveedor/perfil', [\App\Http\Controllers\ProveedorController::class, 'actualizarPerfilProveedor']);
    Route::post('/proveedor/perfil', [\App\Http\Controllers\ProveedorController::class, 'actualizarPerfilProveedor']);
    // Fotos del perfil público (perfil y portada): subir o cambiar, y quitar, sin tocar los demás datos
    Route::post('/proveedor/foto-perfil', [\App\Http\Controllers\ProveedorController::class, 'guardarFotoPerfil']);
    Route::delete('/proveedor/foto-perfil', [\App\Http\Controllers\ProveedorController::class, 'quitarFotoPerfil']);
    Route::post('/proveedor/portada', [\App\Http\Controllers\ProveedorController::class, 'guardarPortada']);
    Route::delete('/proveedor/portada', [\App\Http\Controllers\ProveedorController::class, 'quitarPortada']);
    Route::put('/proveedor/zona', [\App\Http\Controllers\ProveedorController::class, 'actualizarZona']);

    // CRUD de servicios
    Route::get('/servicios', [\App\Http\Controllers\ServicioController::class, 'listarServicios']);
    Route::post('/servicios', [\App\Http\Controllers\ServicioController::class, 'crearServicio']);
    Route::put('/servicios/{id}', [\App\Http\Controllers\ServicioController::class, 'actualizarServicio']);
    Route::delete('/servicios/{id}', [\App\Http\Controllers\ServicioController::class, 'eliminarServicio']);
    Route::patch('/servicios/{id}/activar', [\App\Http\Controllers\ServicioController::class, 'alternarEstadoServicio']);
    // Fotos de servicios (máximo 3)
    Route::post('/servicios/{id}/imagenes', [\App\Http\Controllers\ServicioController::class, 'subirImagenes']);
    Route::delete('/servicios/{id}/imagenes/{imagenId}', [\App\Http\Controllers\ServicioController::class, 'eliminarImagen']);

    // Solicitudes, Cotizaciones y Reservas
    Route::post('/solicitudes', [\App\Http\Controllers\SolicitudServicioController::class, 'crearSolicitud']);
    Route::get('/proveedor/solicitudes', [\App\Http\Controllers\SolicitudServicioController::class, 'obtenerSolicitudesProveedor']);
    Route::get('/cliente/solicitudes', [\App\Http\Controllers\SolicitudServicioController::class, 'obtenerSolicitudesCliente']);
    Route::get('/historial', [\App\Http\Controllers\SolicitudServicioController::class, 'historial']);
    Route::post('/solicitudes/{id}/cotizar', [\App\Http\Controllers\SolicitudServicioController::class, 'cotizarSolicitud']);
    Route::post('/solicitudes/{id}/aceptar', [\App\Http\Controllers\SolicitudServicioController::class, 'aceptarCotizacion']);
    Route::post('/solicitudes/{id}/rechazar', [\App\Http\Controllers\SolicitudServicioController::class, 'rechazarSolicitud']);
    Route::get('/solicitudes/{id}', [\App\Http\Controllers\SolicitudServicioController::class, 'obtenerSolicitud'])->whereNumber('id');
    Route::post('/solicitudes/{id}/ruta', [\App\Http\Controllers\RutaController::class, 'calcular'])->whereNumber('id')->middleware('throttle:15,1,ruta');
    Route::post('/solicitudes/{id}/cancelar', [\App\Http\Controllers\SolicitudServicioController::class, 'cancelarSolicitud']);
    Route::post('/solicitudes/{id}/iniciar', [\App\Http\Controllers\SolicitudServicioController::class, 'iniciarServicio']);
    Route::post('/solicitudes/{id}/completar', [\App\Http\Controllers\SolicitudServicioController::class, 'marcarCompletado']);
    Route::post('/solicitudes/{id}/confirmar', [\App\Http\Controllers\SolicitudServicioController::class, 'confirmarCompletado']);
    Route::post('/solicitudes/{id}/evidencia-proveedor', [\App\Http\Controllers\SolicitudServicioController::class, 'aportarEvidenciaProveedor']);
    Route::post('/admin/disputas/{id}/resolver', [\App\Http\Controllers\SolicitudServicioController::class, 'resolverDisputa']);
    Route::get('/admin/disputas', [\App\Http\Controllers\SolicitudServicioController::class, 'listarDisputas']);

    // Pago protegido (demostración) y puntos
    Route::post('/solicitudes/{id}/pagar', [PagoController::class, 'pagarSolicitud'])->whereNumber('id');
    Route::post('/solicitudes/{id}/codigo-cierre', [PagoController::class, 'cerrarConCodigo'])->whereNumber('id')->middleware('throttle:20,1,codigo-cierre');
    Route::get('/solicitudes/{id}/comision', [PagoController::class, 'comision'])->whereNumber('id');
    Route::get('/cliente/puntos', [PagoController::class, 'puntos']);

    // Citas que se repiten
    Route::get('/citas-recurrentes', [CitaRecurrenteController::class, 'listar']);
    Route::post('/citas-recurrentes', [CitaRecurrenteController::class, 'crear']);
    Route::patch('/citas-recurrentes/{id}', [CitaRecurrenteController::class, 'actualizar'])->whereNumber('id');
    Route::delete('/citas-recurrentes/{id}', [CitaRecurrenteController::class, 'eliminar'])->whereNumber('id');

    // Pedidos de la tienda
    Route::get('/pedidos', [PedidoController::class, 'listar']);
    Route::post('/pedidos', [PedidoController::class, 'crear']);
    Route::get('/pedidos/{id}', [PedidoController::class, 'detalle'])->whereNumber('id');
    Route::post('/pedidos/{id}/avanzar', [PedidoController::class, 'avanzar'])->whereNumber('id');
    Route::post('/pedidos/{id}/entregar', [PedidoController::class, 'entregar'])->whereNumber('id')->middleware('throttle:20,1,entregar-pedido');
    Route::post('/pedidos/{id}/cancelar', [PedidoController::class, 'cancelar'])->whereNumber('id');

    // Mi negocio: resumen, plan, productos, inventario y clientes
    Route::get('/negocio/resumen', [NegocioController::class, 'resumen']);
    Route::get('/negocio/clientes', [NegocioController::class, 'clientes']);
    Route::post('/negocio/clientes/recordar', [NegocioController::class, 'recordar']);
    Route::put('/cliente/preferencias', [\App\Http\Controllers\ClienteController::class, 'preferencias']);
    Route::put('/cliente/ubicacion', [\App\Http\Controllers\ClienteController::class, 'ubicacion']);
    Route::put('/proveedor/preferencias', [NegocioController::class, 'preferencias']);
    Route::get('/negocio/plan', [PlanController::class, 'miPlan']);
    Route::post('/negocio/plan', [PlanController::class, 'cambiar']);
    Route::get('/negocio/productos', [ProductoController::class, 'listar']);
    Route::post('/negocio/productos', [ProductoController::class, 'crear']);
    Route::put('/negocio/productos/{id}', [ProductoController::class, 'actualizar'])->whereNumber('id');
    Route::delete('/negocio/productos/{id}', [ProductoController::class, 'eliminar'])->whereNumber('id');
    Route::patch('/negocio/productos/{id}/activar', [ProductoController::class, 'alternar'])->whereNumber('id');
    Route::post('/negocio/productos/{id}/imagenes', [ProductoController::class, 'subirImagenes'])->whereNumber('id');
    Route::delete('/negocio/productos/{id}/imagenes/{imagenId}', [ProductoController::class, 'eliminarImagen'])->whereNumber(['id', 'imagenId']);
    Route::get('/negocio/inventario', [ProductoController::class, 'inventario']);
    Route::post('/negocio/inventario/{id}/movimientos', [ProductoController::class, 'moverInventario'])->whereNumber('id');

    // Facturación
    Route::get('/facturas', [FacturaController::class, 'listar']);
    Route::post('/facturas', [FacturaController::class, 'crear']);
    Route::get('/facturas/{id}', [FacturaController::class, 'detalle'])->whereNumber('id');
    Route::patch('/facturas/{id}/estado', [FacturaController::class, 'cambiarEstado'])->whereNumber('id');

    // Acuerdo justo
    Route::get('/acuerdo', [AcuerdoController::class, 'miEstado']);
    Route::post('/acuerdo/reportes', [AcuerdoController::class, 'reportar'])->middleware('throttle:10,1,reportar-acuerdo');
    Route::post('/acuerdo/sanciones/{id}/apelar', [AcuerdoController::class, 'apelar'])->whereNumber('id');
    Route::get('/admin/acuerdo', [AcuerdoController::class, 'adminListar']);
    Route::post('/admin/acuerdo/alertas/{id}', [AcuerdoController::class, 'adminResolver'])->whereNumber('id');
    Route::post('/admin/acuerdo/apelaciones/{id}', [AcuerdoController::class, 'adminApelacion'])->whereNumber('id');
    Route::post('/admin/acuerdo/sanciones/{id}/levantar', [AcuerdoController::class, 'adminLevantar'])->whereNumber('id');
    Route::get('/admin/ingresos', [AcuerdoController::class, 'adminIngresos']);

    // Perfil del cliente (PUT para JSON, POST para form-data con foto)
    Route::put('/cliente/perfil', [ClienteController::class, 'actualizarPerfil']);
    Route::post('/cliente/perfil', [ClienteController::class, 'actualizarPerfil']);

    // Notificaciones
    Route::get('/notificaciones', [NotificacionController::class, 'listar']);
    // Aceptar la versión vigente de los términos y la política de datos
    Route::post('/legal/aceptar', [\App\Http\Controllers\LegalController::class, 'aceptar']);
    // Teléfonos que reciben notificaciones push (Firebase)
    Route::post('/dispositivos', [\App\Http\Controllers\DispositivoPushController::class, 'registrar']);
    Route::delete('/dispositivos', [\App\Http\Controllers\DispositivoPushController::class, 'eliminar']);
    Route::post('/notificaciones/leer-todas', [NotificacionController::class, 'marcarTodasLeidas']);
    Route::patch('/notificaciones/{id}/leer', [NotificacionController::class, 'marcarLeida']);

    // Chat / Mensajes
    Route::get('/mensajes/{usuarioId}', [MensajeController::class, 'obtenerConversacion']);
    Route::post('/mensajes', [MensajeController::class, 'enviarMensaje']);
    Route::patch('/mensajes/{id}', [MensajeController::class, 'editarMensaje'])->whereNumber('id');
    Route::delete('/mensajes/{id}', [MensajeController::class, 'eliminarMensaje'])->whereNumber('id');
    Route::get('/conversaciones', [MensajeController::class, 'listarConversaciones']);

    // Reseñas
    Route::post('/resenas', [ResenaController::class, 'crearResena']);
    Route::post('/resenas/{id}/responder', [ResenaController::class, 'responderResena']);
    Route::post('/resenas/{id}/reportar', [ResenaController::class, 'reportarResena']);
    Route::get('/cliente/resenas', [ResenaController::class, 'misResenas']);
    // Denuncias de fotos de reseñas y servicios
    Route::post('/imagenes/{tipo}/{id}/denunciar', [\App\Http\Controllers\DenunciaImagenController::class, 'denunciar'])->whereIn('tipo', ['resena', 'servicio']);
    Route::get('/admin/denuncias-imagenes', [\App\Http\Controllers\DenunciaImagenController::class, 'listar']);
    Route::patch('/admin/denuncias-imagenes/{tipo}/{id}', [\App\Http\Controllers\DenunciaImagenController::class, 'resolver'])->whereIn('tipo', ['resena', 'servicio']);
    Route::get('/admin/resenas-reportadas', [ResenaController::class, 'listarReportadas']);
    Route::patch('/admin/resenas/{id}/moderar', [ResenaController::class, 'moderarResena']);
    Route::delete('/admin/resenas/{id}', [ResenaController::class, 'eliminarResena']);
    // Calificaciones atípicas (IQR): fuera del promedio hasta que el admin las revise
    Route::get('/admin/resenas-atipicas', [ResenaController::class, 'listarAtipicas']);
    Route::patch('/admin/resenas/{id}/atipica', [ResenaController::class, 'revisarAtipica']);
});

// Documento de verificación (cifrado): solo con enlace firmado y temporal que genera la API para el administrador
Route::get('/documentos-verificacion/{documento}', [\App\Http\Controllers\DocumentoVerificacionController::class, 'ver'])
    ->name('documentos.ver')
    ->middleware(['signed:relative', 'throttle:60,1']);

// Términos y Condiciones y Política de Tratamiento de Datos Personales (públicos)
Route::get('/legal/{documento}', [\App\Http\Controllers\LegalController::class, 'mostrar'])
    ->whereIn('documento', ['terminos', 'privacidad']);

// Estado de la solicitud del proveedor (app, sin sesión): enlace firmado que da el registro o el login
Route::get('/verificacion/estado/{id}', [\App\Http\Controllers\EstadoVerificacionController::class, 'mostrar'])
    ->name('verificacion.estado')
    ->whereNumber('id')
    ->middleware('throttle:60,1');
