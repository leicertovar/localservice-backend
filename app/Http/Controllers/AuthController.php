<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use App\Models\Usuario;
use App\Models\Rol;
use App\Models\PerfilCliente;
use App\Models\PerfilProveedor;
use App\Models\VerificacionProveedor;
use App\Models\Consentimiento;
use App\Services\DocumentosLegales;
use App\Services\DecisionesVerificacion;
use App\Services\VerificacionIdentidad;
use App\Models\SesionMovil;
use App\Mail\ProveedorRegistradoMail;
use App\Mail\ProveedorAprobadoMail;
use App\Mail\ProveedorRechazadoMail;
use App\Mail\RestablecerPasswordMail;
use App\Mail\CodigoRecuperacionMail;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;

class AuthController extends Controller
{
    /**
     * Registra un nuevo usuario (Cliente o Proveedor) en la plataforma.
     * Crea de forma automática y asíncrona sus perfiles asociados en español.
     */
    public function registrar(Request $request)
    {
        // 1. Validar los datos de entrada según las reglas específicas de cada rol
        $datosValidados = $request->validate([
            'nombre' => 'required|string|max:255',
            'apellido' => 'nullable|string|max:255',
            'email' => 'required|email|unique:usuarios,email',
            'telefono' => 'nullable|string|unique:usuarios,telefono',
            'password' => 'required|string|min:8|confirmed',
            // Solo cliente o proveedor: los administradores no se crean desde el registro público
            'rol' => 'nullable|in:cliente,proveedor',
            // Reglas obligatorias para Proveedor
            'categoria_servicio' => 'required_if:rol,proveedor|string|max:255',
            // Cédula: la app envía frente y reverso escaneados; el registro web, un solo archivo
            'doc_cedula'  => 'nullable|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'doc_cedula_frente'  => 'nullable|file|mimes:jpg,jpeg,png|max:10240|required_with:doc_cedula_reverso',
            'doc_cedula_reverso' => 'nullable|file|mimes:jpg,jpeg,png|max:10240|required_with:doc_cedula_frente',
            'doc_rut'     => 'required_if:rol,proveedor|file|mimes:pdf,jpg,jpeg,png|max:10240',
            'doc_diploma' => 'required_if:rol,proveedor|file|mimes:pdf,jpg,jpeg,png|max:10240',
            // Número de cédula escrito y datos leídos del reverso (PDF417 / MRZ), para la comparación
            'numero_documento' => 'nullable|digits_between:6,10|required_with:doc_cedula_frente',
            'datos_documento' => 'nullable|string|max:5000',
            // Zona de cobertura del proveedor (app móvil; opcional para el registro web)
            'ciudad' => 'nullable|string|max:255',
            'radio_cobertura_km' => 'nullable|integer|min:1|max:30',
            'latitud' => 'nullable|numeric|between:-90,90|required_with:longitud',
            'longitud' => 'nullable|numeric|between:-180,180|required_with:latitud',
            'barrios_cobertura' => 'nullable|array|max:30',
            'barrios_cobertura.*' => 'string|max:100',
            // Ley 1581 de 2012: aceptación de términos y política (todos) y autorización expresa
            // para los datos sensibles de los documentos (proveedores). La IA es opcional.
            'acepta_terminos' => 'accepted',
            'autoriza_datos_sensibles' => 'accepted_if:rol,proveedor',
            'autoriza_analisis_ia' => 'nullable|boolean',
        ], [
            'acepta_terminos.accepted' => 'Debes aceptar los términos y la política de privacidad.',
            'autoriza_datos_sensibles.accepted_if' => 'Debes autorizar el tratamiento de tus documentos para verificar tu identidad.',
        ]);

        // El proveedor debe enviar la cédula: escaneada por ambos lados (app) o en un archivo (web)
        if (($datosValidados['rol'] ?? 'cliente') === 'proveedor' && !$request->hasFile('doc_cedula') && !$request->hasFile('doc_cedula_frente')) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'doc_cedula_frente' => 'Escanea o sube tu cédula por ambos lados.',
            ]);
        }

        // 2. Mapear el rol del formato string recibido al ID numérico relacional
        $nombreRol = $datosValidados['rol'] ?? 'cliente';
        $rolId = 1; // ID 1 representa al Cliente
        if ($nombreRol === 'proveedor') {
            $rolId = 2; // ID 2 representa al Proveedor
        } elseif ($nombreRol === 'admin') {
            $rolId = 3; // ID 3 representa al Administrador
        }

        // 3. Evaluar estado de aprobación inicial:
        // Los proveedores requieren validación de documentos física por el admin (registran en falso)
        // Los clientes y administradores se aprueban por defecto de forma directa (registran en verdadero)
        $estaAprobado = ($nombreRol !== 'proveedor');

        // 4. Crear el registro del Usuario en la tabla 'usuarios'
        $usuario = Usuario::create([
            'nombre' => $datosValidados['nombre'],
            'apellido' => $datosValidados['apellido'] ?? null,
            'email' => $datosValidados['email'],
            'telefono' => $datosValidados['telefono'] ?? null,
            'password' => Hash::make($datosValidados['password']),
            'rol_id' => $rolId,
            'esta_aprobado' => $estaAprobado,
        ]);

        // Prueba de la autorización del titular (Ley 1581 de 2012)
        Consentimiento::registrar($usuario, 'terminos', true, 'registro', $request);
        Consentimiento::registrar($usuario, 'privacidad', true, 'registro', $request);
        if ($nombreRol === 'proveedor') {
            Consentimiento::registrar($usuario, 'datos_sensibles', true, 'registro', $request);
            Consentimiento::registrar($usuario, 'analisis_ia', $request->boolean('autoriza_analisis_ia'), 'registro', $request);
        }

        $correoEnviado = false;
        $errorCorreo = null;

        // 5. Estructurar y guardar los perfiles adicionales específicos del rol
        if ($nombreRol === 'proveedor') {
            $perfil = PerfilProveedor::create([
                'usuario_id' => $usuario->id,
                'categoria_servicio' => $datosValidados['categoria_servicio'],
                'biografia' => $request->input('biografia'),
                'anios_experiencia' => $request->input('anios_experiencia', 0),
                'precio_por_hora' => $request->input('precio_por_hora', 0.00),
                'habilidades' => $request->input('habilidades'),
                'horario_atencion' => $request->input('horario_atencion'),
                'ciudad' => $datosValidados['ciudad'] ?? null,
                'radio_cobertura_km' => $datosValidados['radio_cobertura_km'] ?? null,
                'barrios_cobertura' => $datosValidados['barrios_cobertura'] ?? null,
                'latitud' => $datosValidados['latitud'] ?? null,
                'longitud' => $datosValidados['longitud'] ?? null,
                'esta_verificado' => false,
            ]);

            // Documentos cifrados (ya no en el disco público) y verificación con el porcentaje de
            // coincidencia entre la cédula leída y el registro, lista para el agente de IA
            $perfil->update(VerificacionIdentidad::registrar($usuario, $request));

            // Despachar la notificación por correo informando sobre el registro y la verificación pendiente
            try {
                Mail::to($usuario->email)->send(new ProveedorRegistradoMail($usuario));
                $correoEnviado = true;
            } catch (\Exception $e) {
                // Se registra el fallo del SMTP en los logs del servidor para no detener la petición
                Log::error('Fallo en el envío del correo SMTP para nuevo proveedor: ' . $e->getMessage());
                $errorCorreo = $e->getMessage();
            }
        } elseif ($nombreRol === 'cliente') {
            // Crear el Perfil de Cliente vinculado al Usuario (sin dirección obligatoria inicial)
            PerfilCliente::create([
                'usuario_id' => $usuario->id,
                'direccion' => $request->input('direccion'),
                'ciudad' => $request->input('ciudad'),
            ]);
        }

        // 6. Emitir el token JWT primario para la sesión recién creada
        $token = JWTAuth::fromUser($usuario);

        return response()->json([
            'mensaje' => 'Usuario registrado con éxito en LocalService.',
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'email' => $usuario->email,
                'rol' => $nombreRol,
                'esta_aprobado' => $usuario->esta_aprobado,
            ],
            'perfil_proveedor_creado' => $nombreRol === 'proveedor',
            // La app muestra el estado de la solicitud (analizando, en revisión, verificado…)
            'verificacion' => $nombreRol === 'proveedor'
                ? VerificacionProveedor::firstWhere('usuario_id', $usuario->id)?->resumenParaApp()
                : null,
            'perfil_cliente_creado' => $nombreRol === 'cliente',
            'notificacion_correo' => [
                'enviado' => $correoEnviado,
                'error' => $errorCorreo,
            ],
            'token_acceso' => $token,
            'tipo_token' => 'bearer',
        ], 201);
    }

    /**
     * Inicia sesión del usuario autenticando credenciales.
     * Implementa un bloqueo estricto si el proveedor no ha sido aprobado por el administrador.
     */
    public function iniciarSesion(Request $request)
    {
        // 1. Validar la estructura de la solicitud
        $credenciales = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        // 2. Intentar autenticar contra la base de datos de usuarios
        if (!$token = JWTAuth::attempt([
            'email' => $credenciales['email'],
            'password' => $credenciales['password']
        ])) {
            return response()->json(['mensaje' => 'Credenciales inválidas.'], 401);
        }

        $usuario = JWTAuth::user();

        // 3. CONTROL DE ACCESO CRÍTICO: Bloquear proveedores con estatus pendiente
        if (!$usuario->esta_aprobado) {
            try {
                // Revocar el JWT generado inmediatamente para cerrar cualquier canal de acceso
                JWTAuth::invalidate($token);
            } catch (\Exception $e) {
                // Ignorar si no se puede revocar en el driver
            }
            
            return response()->json([
                'mensaje' => 'Su cuenta aún no ha sido aprobada por el administrador. Por favor, espere la verificación de sus documentos.',
                // La app abre la pantalla de estado de la solicitud con este enlace
                'verificacion' => VerificacionProveedor::firstWhere('usuario_id', $usuario->id)?->resumenParaApp(),
            ], 403);
        }

        // 4. Si el usuario había desactivado su cuenta, iniciar sesión la reactiva
        $cuentaReactivada = $this->reactivarSiEstaDesactivada($usuario);

        // 5. Cargar relación de rol para anexar detalles informativos en la respuesta
        $usuario->load('rol');

        return response()->json([
            'mensaje' => 'Inicio de sesión exitoso.',
            'cuenta_reactivada' => $cuentaReactivada,
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'email' => $usuario->email,
                'rol' => $usuario->rol ? $usuario->rol->nombre : null,
                'esta_aprobado' => $usuario->esta_aprobado,
                // Términos o política sin aceptar (versión nueva o cuenta creada con Google)
                'legal_pendiente' => DocumentosLegales::pendientes($usuario),
            ],
            'token_acceso' => $token,
            'tipo_token' => 'bearer',
        ]);
    }

    /**
     * App móvil: inicio de sesión con Google.
     * Recibe el idToken del plugin nativo, lo valida con Google y devuelve el JWT de LocalService.
     * Si el correo no tiene cuenta, se crea una de cliente aprobada.
     */
    public function iniciarSesionGoogle(Request $request)
    {
        $datosValidados = $request->validate([
            'id_token' => 'required|string',
        ]);

        $clienteId = config('services.google.client_id');
        if (!$clienteId) {
            Log::error('GOOGLE_CLIENT_ID no está configurado en el .env del backend.');
            return response()->json(['mensaje' => 'El inicio de sesión con Google no está disponible.'], 503);
        }

        // 1. Validar el token con Google (firma y vigencia); luego audiencia, emisor y correo
        try {
            $respuesta = Http::timeout(10)->get('https://oauth2.googleapis.com/tokeninfo', [
                'id_token' => $datosValidados['id_token'],
            ]);
        } catch (\Exception $e) {
            Log::error('No se pudo contactar a Google para validar el idToken: ' . $e->getMessage());
            return response()->json(['mensaje' => 'No pudimos contactar a Google. Inténtalo de nuevo.'], 503);
        }

        $datosGoogle = $respuesta->json();
        $tokenValido = $respuesta->successful()
            && ($datosGoogle['aud'] ?? null) === $clienteId
            && in_array($datosGoogle['iss'] ?? null, ['accounts.google.com', 'https://accounts.google.com'], true)
            && ($datosGoogle['email_verified'] ?? null) === 'true'
            && !empty($datosGoogle['email']);

        if (!$tokenValido) {
            return response()->json(['mensaje' => 'La sesión de Google no es válida. Inténtalo de nuevo.'], 401);
        }

        // 2. Buscar la cuenta por correo o crear una de cliente
        $email = strtolower($datosGoogle['email']);
        $usuario = Usuario::whereRaw('LOWER(email) = ?', [$email])->first();
        $cuentaNueva = false;

        if (!$usuario) {
            $usuario = DB::transaction(function () use ($datosGoogle, $email) {
                $nuevo = Usuario::create([
                    'nombre' => $datosGoogle['given_name'] ?? ($datosGoogle['name'] ?? 'Usuario'),
                    'apellido' => $datosGoogle['family_name'] ?? null,
                    'email' => $email,
                    // Contraseña aleatoria: podrá definir una propia con "¿Olvidaste tu contraseña?"
                    'password' => Hash::make(Str::random(40)),
                    'rol_id' => 1, // Cliente
                    'esta_aprobado' => true,
                ]);

                PerfilCliente::create(['usuario_id' => $nuevo->id]);

                return $nuevo;
            });
            $cuentaNueva = true;
        }

        // 3. Mismo control de acceso que el login con contraseña
        if (!$usuario->esta_aprobado) {
            return response()->json([
                'mensaje' => 'Su cuenta aún no ha sido aprobada por el administrador. Por favor, espere la verificación de sus documentos.',
                // La app abre la pantalla de estado de la solicitud con este enlace
                'verificacion' => VerificacionProveedor::firstWhere('usuario_id', $usuario->id)?->resumenParaApp(),
            ], 403);
        }

        $cuentaReactivada = $this->reactivarSiEstaDesactivada($usuario);
        $token = JWTAuth::fromUser($usuario);
        $usuario->load('rol');

        return response()->json([
            'mensaje' => $cuentaNueva ? 'Cuenta creada con Google.' : 'Inicio de sesión exitoso.',
            'cuenta_nueva' => $cuentaNueva,
            'cuenta_reactivada' => $cuentaReactivada,
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'email' => $usuario->email,
                'rol' => $usuario->rol ? $usuario->rol->nombre : null,
                'esta_aprobado' => $usuario->esta_aprobado,
                // Términos o política sin aceptar (versión nueva o cuenta creada con Google)
                'legal_pendiente' => DocumentosLegales::pendientes($usuario),
            ],
            'token_acceso' => $token,
            'tipo_token' => 'bearer',
        ], $cuentaNueva ? 201 : 200);
    }

    /**
     * Administrador: Devuelve el listado de proveedores pendientes de verificación de identidad.
     */
    public function obtenerProveedoresPendientes()
    {
        // 1. Verificar roles del emisor
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        // 2. Filtrar proveedores pendientes de aprobación junto a sus perfiles públicos
        $proveedoresPendientes = Usuario::where('rol_id', 2)
            ->where('esta_aprobado', false)
            ->with(['perfilProveedor', 'verificacionProveedor'])
            ->get()
            ->each(fn ($u) => $u->perfilProveedor?->conDocumentos());

        return response()->json([
            'proveedores_pendientes' => $proveedoresPendientes
        ]);
    }

    /**
     * Administrador: Valida y aprueba la cuenta y documentación de un proveedor.
     * Actualiza estados, activa la insignia del perfil público y envía correo SMTP de confirmación.
     */
    public function aprobarProveedor(Request $request, $id)
    {
        // 1. Verificar privilegios del emisor
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        // 2. Buscar al proveedor con su perfil
        $usuario = Usuario::with('perfilProveedor')->find($id);

        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        // 3. Confirmar que el usuario objetivo sea de rol proveedor
        if ($usuario->rol_id !== 2) {
            return response()->json([
                'mensaje' => 'El usuario especificado no pertenece a la categoría de proveedores.'
            ], 400);
        }

        // 4. Validar si ya está activo
        if ($usuario->esta_aprobado) {
            return response()->json([
                'mensaje' => 'Este proveedor ya se encuentra aprobado y activo.'
            ], 400);
        }

        // 5. Activar la cuenta y la insignia, registrar la decisión y enviar el correo
        //    (lo mismo que hace el agente de IA cuando verifica solo)
        $correo = DecisionesVerificacion::aprobar($usuario, 'admin', $administrador->id);
        $correoEnviado = $correo['enviado'];
        $errorCorreo = $correo['error'];

        return response()->json([
            'mensaje' => 'Proveedor aprobado con éxito y cuenta activada de forma correcta.',
            'usuario' => [
                'id' => $usuario->id,
                'nombre' => $usuario->nombre,
                'email' => $usuario->email,
                'esta_aprobado' => $usuario->esta_aprobado,
            ],
            'notificacion_correo' => [
                'enviado' => $correoEnviado,
                'error' => $errorCorreo,
            ]
        ], 200);
    }

    /**
     * Refresca la sesión activa emitiendo un nuevo token JWT de renovación.
     */
    public function refrescarToken()
    {
        try {
            $token = JWTAuth::refresh(JWTAuth::getToken());
            return response()->json([
                'token_acceso' => $token,
                'tipo_token' => 'bearer',
            ]);
        } catch (JWTException $e) {
            return response()->json(['mensaje' => 'No se pudo refrescar el token de acceso.'], 401);
        }
    }

    /**
     * Invalida de forma permanente la sesión activa del emisor.
     */
    public function cerrarSesion()
    {
        try {
            JWTAuth::invalidate(JWTAuth::getToken());
            return response()->json(['mensaje' => 'Sesión cerrada exitosamente en el servidor.']);
        } catch (JWTException $e) {
            return response()->json(['mensaje' => 'Error al intentar cerrar la sesión.'], 500);
        }
    }

    /**
     * Devuelve el objeto del usuario autenticado con todo su rol y perfil cargado en español.
     */
    public function obtenerUsuarioAutenticado()
    {
        $usuario = JWTAuth::user();
        if (!$usuario) {
            return response()->json(['mensaje' => 'No autorizado'], 401);
        }

        // Cargar las relaciones relacionales de perfiles en español
        $usuario->load(['rol', 'perfilCliente', 'perfilProveedor']);
        // Términos o política sin aceptar: la web y la app piden aceptarlos al entrar
        $usuario->setAttribute('legal_pendiente', DocumentosLegales::pendientes($usuario));
        return response()->json($usuario);
    }

    /**
     * Administrador: Obtiene la lista completa de todos los usuarios registrados
     * con sus perfiles de cliente y proveedor correspondientes.
     */
    public function obtenerUsuarios()
    {
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        $usuarios = Usuario::with(['rol', 'perfilCliente', 'perfilProveedor', 'verificacionProveedor'])->get()
            ->each(fn ($u) => $u->perfilProveedor?->conDocumentos());

        return response()->json([
            'usuarios' => $usuarios
        ]);
    }

    /**
     * Administrador: Elimina a un usuario de la base de datos de manera definitiva.
     */
    public function eliminarUsuario($id)
    {
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        $usuario = Usuario::find($id);
        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        // Evitar que el administrador se elimine a sí mismo
        if ($usuario->id === $administrador->id) {
            return response()->json(['mensaje' => 'No puedes eliminar tu propia cuenta de administrador.'], 400);
        }

        $usuario->delete();

        return response()->json([
            'mensaje' => 'Usuario eliminado con éxito de LocalService.'
        ]);
    }

    /**
     * Administrador: Rechaza la verificación de un proveedor, guarda nota y envía correo.
     */
    public function rechazarProveedor(Request $request, $id)
    {
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        $usuario = Usuario::with('perfilProveedor')->find($id);
        if (!$usuario) {
            return response()->json(['mensaje' => 'Usuario no encontrado.'], 404);
        }

        $nota = $request->input('nota', null);

        // Métrica de acuerdo IA/administrador (la cuenta se elimina enseguida)
        DecisionesVerificacion::registrarAcuerdo(VerificacionProveedor::firstWhere('usuario_id', $usuario->id), VerificacionProveedor::RECHAZADO);

        // Guardar nota en el perfil antes de eliminar
        if ($usuario->perfilProveedor && $nota) {
            $usuario->perfilProveedor->update(['nota_rechazo' => $nota]);
        }

        $correoEnviado = false;
        $errorCorreo = null;

        try {
            Mail::to($usuario->email)->send(new ProveedorRechazadoMail($usuario->nombre, $nota));
            $correoEnviado = true;
        } catch (\Exception $e) {
            Log::error('Fallo al enviar correo de rechazo: ' . $e->getMessage());
            $errorCorreo = $e->getMessage();
        }

        $usuario->delete();

        return response()->json([
            'mensaje' => 'Solicitud rechazada. Se notificó al proveedor por correo.',
            'notificacion_correo' => ['enviado' => $correoEnviado, 'error' => $errorCorreo],
        ]);
    }

    /**
     * Administrador: Ver documento de un proveedor pendiente.
     */
    public function verDocumentoProveedor($id)
    {
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado.'], 403);
        }

        $usuario = Usuario::with('perfilProveedor')->find($id);
        if (!$usuario || !$usuario->perfilProveedor) {
            return response()->json(['mensaje' => 'Proveedor no encontrado.'], 404);
        }

        $p = $usuario->perfilProveedor;
        return response()->json([
            'nombre' => $usuario->nombre . ' ' . $usuario->apellido,
            'email' => $usuario->email,
            'categoria' => $p->categoria_servicio,
            // Enlaces firmados y temporales: los archivos están cifrados en el disco privado
            'doc_cedula'  => $p->doc_cedula,
            'doc_cedula_reverso' => $p->doc_cedula_reverso,
            'doc_rut'     => $p->doc_rut,
            'doc_diploma' => $p->doc_diploma,
            'verificacion' => $usuario->verificacionProveedor,
        ]);
    }

    /**
     * Administrador: Compila estadísticas reales sobre usuarios, roles, verificaciones y servicios.
     */
    public function obtenerEstadisticas()
    {
        $administrador = JWTAuth::user();
        if (!$administrador || $administrador->rol_id !== 3) {
            return response()->json(['mensaje' => 'Acceso denegado. Se requieren privilegios de administrador.'], 403);
        }

        $totalUsuarios = Usuario::count();
        $proveedoresVerificados = Usuario::where('rol_id', 2)->where('esta_aprobado', true)->count();
        $verificacionesPendientes = Usuario::where('rol_id', 2)->where('esta_aprobado', false)->count();
        
        // Contadores por rol
        $totalClientes = Usuario::where('rol_id', 1)->count();
        $totalProveedores = Usuario::where('rol_id', 2)->count();

        // Contadores por categoría de servicio populares
        $categorias = PerfilProveedor::selectRaw('categoria_servicio, count(*) as total')
            ->groupBy('categoria_servicio')
            ->orderBy('total', 'desc')
            ->get();

        return response()->json([
            'total_usuarios' => $totalUsuarios,
            'proveedores_verificados' => $proveedoresVerificados,
            'verificaciones_pendientes' => $verificacionesPendientes,
            'resenas_reportadas' => 0, // Mock para cumplir con la UI existente
            'clientes_count' => $totalClientes,
            'proveedores_count' => $totalProveedores,
            'categorias' => $categorias
        ]);
    }

    /**
     * Solicita la recuperación de contraseña enviando un enlace con un token seguro.
     */
    public function solicitarRecuperacionPassword(Request $request)
    {
        // 1. Validar que el correo exista en el sistema
        $datosValidados = $request->validate([
            'email' => 'required|email|exists:usuarios,email',
        ]);

        $email = $datosValidados['email'];
        $usuario = Usuario::where('email', $email)->first();

        // 2. Generar un token seguro y único
        $token = Str::random(60);

        // 3. Registrar o actualizar el token en la tabla 'password_reset_tokens'
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($token), // Almacenamos el hash por seguridad
                'created_at' => Carbon::now()
            ]
        );

        $correoEnviado = false;
        $errorCorreo = null;

        // 4. Enviar el correo de restablecimiento en español
        try {
            Mail::to($email)->send(new RestablecerPasswordMail($usuario, $token, $email));
            $correoEnviado = true;
        } catch (\Exception $e) {
            Log::error('Fallo al enviar correo de recuperación SMTP: ' . $e->getMessage());
            $errorCorreo = $e->getMessage();
        }

        return response()->json([
            'mensaje' => 'Se ha enviado un enlace de recuperación a su correo electrónico.',
            'notificacion_correo' => [
                'enviado' => $correoEnviado,
                'error' => $errorCorreo
            ]
        ]);
    }

    /** Minutos de validez del código de recuperación (app móvil). */
    private const MINUTOS_VALIDEZ_CODIGO = 15;

    /** Intentos fallidos permitidos antes de invalidar el código. */
    private const MAX_INTENTOS_CODIGO = 5;

    /**
     * App móvil: envía un código de 6 dígitos al correo para recuperar la contraseña.
     * Responde lo mismo exista o no la cuenta, para no revelar qué correos están registrados.
     */
    public function solicitarCodigoRecuperacion(Request $request)
    {
        $datosValidados = $request->validate([
            'email' => 'required|email',
        ]);

        $email = $datosValidados['email'];
        $respuesta = [
            'mensaje' => 'Si el correo está registrado, te enviamos un código de verificación.',
            'minutos_validez' => self::MINUTOS_VALIDEZ_CODIGO,
        ];

        $usuario = Usuario::where('email', $email)->first();
        if (!$usuario) {
            return response()->json($respuesta);
        }

        // 1. Generar el código y guardarlo cifrado (reemplaza cualquier código anterior)
        $codigo = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);

        DB::table('codigos_recuperacion')->updateOrInsert(
            ['email' => $email],
            [
                'codigo' => Hash::make($codigo),
                'intentos' => 0,
                'created_at' => Carbon::now(),
            ]
        );

        // 2. Enviar el correo con el código
        try {
            Mail::to($email)->send(new CodigoRecuperacionMail($usuario, $codigo, self::MINUTOS_VALIDEZ_CODIGO));
        } catch (\Exception $e) {
            Log::error('Fallo al enviar el código de recuperación SMTP: ' . $e->getMessage());
            DB::table('codigos_recuperacion')->where('email', $email)->delete();

            return response()->json([
                'mensaje' => 'No pudimos enviar el correo en este momento. Inténtalo de nuevo más tarde.',
            ], 503);
        }

        return response()->json($respuesta);
    }

    /**
     * App móvil: valida el código de recuperación.
     * Si es correcto, devuelve un token de un solo uso para /auth/restablecer-password.
     */
    public function verificarCodigoRecuperacion(Request $request)
    {
        $datosValidados = $request->validate([
            'email' => 'required|email',
            'codigo' => 'required|digits:6',
        ]);

        $email = $datosValidados['email'];
        $registro = DB::table('codigos_recuperacion')->where('email', $email)->first();

        // 1. Debe existir un código vigente
        $expirado = $registro
            && Carbon::parse($registro->created_at)->addMinutes(self::MINUTOS_VALIDEZ_CODIGO)->isPast();

        if (!$registro || $expirado) {
            DB::table('codigos_recuperacion')->where('email', $email)->delete();
            return response()->json([
                'mensaje' => 'El código expiró o no es válido. Solicita uno nuevo.',
                'codigo_expirado' => true,
            ], 400);
        }

        // 2. Comparar el código; cada fallo consume un intento
        if (!Hash::check($datosValidados['codigo'], $registro->codigo)) {
            $intentos = $registro->intentos + 1;
            $restantes = self::MAX_INTENTOS_CODIGO - $intentos;

            if ($restantes <= 0) {
                DB::table('codigos_recuperacion')->where('email', $email)->delete();
                return response()->json([
                    'mensaje' => 'Superaste el número de intentos. Solicita un código nuevo.',
                    'codigo_expirado' => true,
                ], 400);
            }

            DB::table('codigos_recuperacion')->where('email', $email)->update(['intentos' => $intentos]);
            return response()->json([
                'mensaje' => 'El código es incorrecto.',
                'intentos_restantes' => $restantes,
            ], 400);
        }

        // 3. Código correcto: se consume y se emite el token que usa restablecerPassword()
        DB::table('codigos_recuperacion')->where('email', $email)->delete();

        $token = Str::random(60);
        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $email],
            [
                'token' => Hash::make($token),
                'created_at' => Carbon::now(),
            ]
        );

        return response()->json([
            'mensaje' => 'Código verificado. Ya puedes crear tu nueva contraseña.',
            'token' => $token,
        ]);
    }

    /**
     * Restablece la contraseña del usuario tras validar el token enviado.
     */
    public function restablecerPassword(Request $request)
    {
        // 1. Validar datos requeridos
        $datosValidados = $request->validate([
            'email' => 'required|email|exists:usuarios,email',
            'token' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $email = $datosValidados['email'];
        $token = $datosValidados['token'];

        // 2. Buscar el registro del token
        $registroToken = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->first();

        if (!$registroToken) {
            return response()->json(['mensaje' => 'No se ha solicitado recuperación para esta cuenta o el token es inválido.'], 400);
        }

        // 3. Validar si el token ha expirado (30 minutos de validez)
        $fechaCreacion = Carbon::parse($registroToken->created_at);
        if ($fechaCreacion->addMinutes(30)->isPast()) {
            DB::table('password_reset_tokens')->where('email', $email)->delete();
            return response()->json(['mensaje' => 'El enlace de recuperación ha expirado. Por favor, solicite uno nuevo.'], 400);
        }

        // 4. Validar el token cifrado
        if (!Hash::check($token, $registroToken->token)) {
            return response()->json(['mensaje' => 'Token de seguridad inválido o corrompido.'], 400);
        }

        // 5. Restablecer la contraseña en la cuenta del usuario
        $usuario = Usuario::where('email', $email)->first();
        $usuario->password = Hash::make($datosValidados['password']);
        $usuario->save();

        // Quien recupera la contraseña puede haberla perdido por robo: cerrar las sesiones recordadas
        SesionMovil::revocarDeUsuario($usuario->id, 'recuperacion_password');

        // 6. Eliminar el token usado para evitar dobles solicitudes
        DB::table('password_reset_tokens')->where('email', $email)->delete();

        return response()->json([
            'mensaje' => 'Su contraseña ha sido restablecida con éxito. Ya puede iniciar sesión.'
        ]);
    }

    /**
     * Reactiva una cuenta que su dueño había desactivado (ver CuentaController).
     */
    private function reactivarSiEstaDesactivada(Usuario $usuario): bool
    {
        if (!$usuario->desactivado_en) {
            return false;
        }
        $usuario->desactivado_en = null;
        $usuario->save();
        return true;
    }
}
