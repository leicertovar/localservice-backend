<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="docs/brand/horizontal-invertido.svg">
    <img src="docs/brand/horizontal.svg" alt="LocalService" width="360">
  </picture>
</p>

<h3 align="center">API REST de LocalService</h3>

<p align="center">
  Conecta a clientes con proveedores de servicios locales de confianza: registro con verificación de identidad,
  solicitudes y cotizaciones, chat en tiempo real, reseñas y panel de administración.
</p>

<p align="center">
  <img alt="PHP" src="https://img.shields.io/badge/PHP-8.2+-777BB4?logo=php&logoColor=white">
  <img alt="Laravel" src="https://img.shields.io/badge/Laravel-12-FF2D20?logo=laravel&logoColor=white">
  <img alt="PostgreSQL" src="https://img.shields.io/badge/PostgreSQL-16+-4169E1?logo=postgresql&logoColor=white">
  <img alt="JWT" src="https://img.shields.io/badge/Auth-JWT-132651">
  <img alt="Railway" src="https://img.shields.io/badge/Deploy-Railway-0B0D0E?logo=railway&logoColor=white">
</p>

---

## Enlaces del proyecto

| Recurso | Enlace |
|---|---|
| Tablero de Jira | [Tablero Jira · SCRUM](https://servicioslocales.atlassian.net/jira/software/projects/SCRUM/boards/1?atlOrigin=eyJpIjoiM2ZiYzBkMDFlOTNiNDY1NWEwMGExZWMzY2Y1NjBlZDIiLCJwIjoiaiJ9) |
| Página web desplegada | [local-service.site](https://local-service.site) · [localservice.ds2.eleueleo.com](http://localservice.ds2.eleueleo.com) |
| API en producción | [localservice-api.up.railway.app](https://localservice-api.up.railway.app) |
| Repositorios relacionados | `localservice-frontend` (web) · `localservice-movil` (app Android) |

## Integrantes del grupo

| Integrante | Código |
|---|---|
| Leicer Tovar Chiripua | 2279391 |
| Isabel Sofía Montaño Riascos | 2366347 |
| Wuendi Nayelhi Rodríguez Plaza | 2366710 |

---

## Funcionalidades

- **Autenticación** con JWT para clientes, proveedores y administradores, inicio con Google y sesión
  recordada en la app móvil (refresh rotativo).
- **Registro de proveedores con verificación de identidad**: cédula (frente y reverso), RUT y diploma,
  guardados **cifrados**; comparación con la lectura del código PDF417 o la zona MRZ hecha en el teléfono.
- **Agente de IA (Gemini)** que revisa los documentos y calcula un puntaje de confianza, con modos
  `apagado`, `sombra` y `automatico`, rotación entre dos claves y modelos de respaldo.
  Ver [VERIFICACION_IA.md](VERIFICACION_IA.md).
- **Servicios y solicitudes**: catálogo por categoría, zona de cobertura con mapa (punto base y radio),
  cotizaciones y ciclo `pendiente → cotizado → aceptada → en_curso → completada`.
- **Chat en tiempo real** con Laravel Reverb (servicio aparte) y sondeo de respaldo; adjuntos e historial.
- **Reseñas** (una por solicitud completada) con detección de valores atípicos por IQR, fotos y denuncias.
- **Notificaciones** en la app y **push** con Firebase Cloud Messaging; correos transaccionales.
- **Panel de administración**: usuarios, verificación de proveedores, reseñas, denuncias, disputas y estadísticas.
- **Planes y negocio** (propuesta por validar): planes Base, Impulso, Negocio y Equipo ([`config/planes.php`](config/planes.php)),
  tienda, inventario, pedidos, facturación, clientes, puntos y citas que se repiten.
- **Pago protegido en modo demostración**: registra la retención, la comisión, el código de cierre y el reembolso,
  pero **no cobra dinero real**. La factura electrónica tampoco se envía a la DIAN.
- **Acuerdo justo**: el chat oculta datos de contacto antes de cerrar el trato; un administrador revisa cada alerta y
  toda medida se puede apelar.
- **Cumplimiento legal** (Ley 1581 de 2012): términos y política de datos versionados y registro de
  cada consentimiento.

## Tecnologías

| Área | Herramientas |
|---|---|
| Framework | Laravel 12 · PHP 8.2+ |
| Base de datos | PostgreSQL |
| Autenticación | `tymon/jwt-auth` · Google Identity |
| Tiempo real | Laravel Reverb (WebSockets) |
| Colas | Queue `database` con worker dedicado |
| IA | Google Gemini (`generateContent` con salida JSON estructurada) |
| Push | Firebase Cloud Messaging (`google/auth`) |
| Pruebas | Pest 3 |

## Estructura

```
app/
├── Console/Commands/      # verificacion:evaluar, verificacion:diagnostico, documentos:mover-a-bd, recordatorios…
├── Http/Controllers/      # Auth, Servicio, SolicitudServicio, Mensaje, Resena, AdminVerificacion, Legal…
├── Jobs/                  # EvaluarProveedorConIA
├── Mail/                  # Correos transaccionales
├── Models/
└── Services/
    ├── VerificacionIA/    # ClienteGemini, PromptVerificacion, EvaluadorProveedor, AgenteVerificacion
    ├── DocumentosCifrados.php
    └── DocumentosLegales.php
resources/legal/           # Términos y política de datos (Markdown)
routes/api.php             # Rutas de la API (/api/…)
tests/Feature/             # Pruebas con Pest
```

---

## Puesta en marcha local

### Requisitos

- PHP 8.2 o superior con las extensiones `pdo_pgsql`, `mbstring`, `openssl` y `fileinfo`
- Composer 2
- PostgreSQL

### Instalación

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan jwt:secret
```

Configura la base de datos en `.env` y crea las tablas:

```bash
php artisan migrate --seed
php artisan serve            # http://127.0.0.1:8000
```

Para mostrar el rediseño con datos ficticios (proveedores, tienda, pedidos e historial):

```bash
php artisan db:seed --class=DemoSeeder
```

Cuentas de ejemplo: `ana@demo.test` (cliente), `andres@demo.test` (proveedor, plan Negocio) y `admin@demo.test`.
La contraseña está en `DemoSeeder::CLAVE`. No se carga en producción.

Para el chat en tiempo real, en otra terminal:

```bash
php artisan reverb:start --port=6001
```

### Variables de entorno principales

| Variable | Uso |
|---|---|
| `APP_KEY` | Cifra los documentos de verificación. **No debe cambiar** una vez hay datos |
| `DB_*` | Conexión a PostgreSQL |
| `FRONTEND_URL` | Origen permitido por CORS (por defecto `http://localhost:8080`) |
| `JWT_SECRET` | Firma de los tokens |
| `GOOGLE_CLIENT_ID` | Inicio de sesión con Google |
| `MAIL_*` | Envío de correos |
| `REVERB_*` | Servidor de WebSockets |
| `FIREBASE_CREDENTIALS_JSON` | Notificaciones push |
| `QUEUE_CONNECTION` | `sync` en local, `database` en producción |
| `VERIFICACION_MODO` | `apagado` · `sombra` · `automatico` |
| `GEMINI_API_KEY`, `GEMINI_API_KEY_2` | Claves de Gemini (las llamadas rotan entre ambas) |
| `LEGAL_*` | Datos del responsable del tratamiento en los documentos legales |

La lista completa y comentada está en [`.env.example`](.env.example).

## Comandos útiles

| Comando | Descripción |
|---|---|
| `php artisan test` | Ejecuta las pruebas (SQLite en memoria; Gemini simulado) |
| `php artisan queue:work` | Procesa la cola (correos y evaluaciones de la IA) |
| `php artisan citas:recurrentes` | Prepara la siguiente cita de quienes repiten un servicio (se ejecuta sola cada día) |
| `php artisan verificacion:diagnostico` | Revisa modo, cola, claves, acceso a documentos y conexión con Gemini |
| `php artisan verificacion:evaluar {correo}` | Evalúa con IA la verificación de un proveedor en el momento |
| `php artisan documentos:mover-a-bd` | Pasa los documentos cifrados antiguos del disco a la base de datos |

---

## Despliegue (Railway)

El backend se despliega como tres servicios del mismo repositorio, con las **mismas variables**
(en especial `APP_KEY`):

| Servicio | Comando de inicio |
|---|---|
| **API web** | Por defecto de Railway; ejecutar `php artisan migrate --force` en cada versión |
| **Worker** | `sh -c "while true; do php artisan queue:work --tries=3 --backoff=30 --max-time=3600 --timeout=60; sleep 1; done"` |
| **Reverb** | `php artisan reverb:start --host=0.0.0.0 --port=$PORT` · ver [DESPLIEGUE_REVERB.md](DESPLIEGUE_REVERB.md) |

## Documentación adicional

- [VERIFICACION_IA.md](VERIFICACION_IA.md): modos del agente de IA, reglas del puntaje y diagnóstico.
- [DESPLIEGUE_REVERB.md](DESPLIEGUE_REVERB.md): despliegue del servidor de WebSockets.

---

<p align="center"><sub>Proyecto académico · LocalService © 2026</sub></p>
