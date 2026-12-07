<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\URL;

/**
 * Verificación de identidad del proveedor: lectura de la cédula, coincidencia con el registro y,
 * más adelante, la puntuación del agente de IA que decide si se aprueba sola o va al administrador.
 */
class VerificacionProveedor extends Model
{
    protected $table = 'verificaciones_proveedor';

    /** Estados del flujo (historia de usuario del agente de IA). */
    public const PENDIENTE = 'pendiente';             // esperando a la IA
    public const VERIFICADO = 'verificado';
    public const REVISION_MANUAL = 'revision_manual'; // la decide una persona
    public const RECHAZADO = 'rechazado';             // la cuenta queda bloqueada (no se elimina)

    /** La huella no sale de la API. */
    protected $hidden = ['numero_documento_hash'];

    protected $fillable = [
        'usuario_id',
        'estado',
        'numero_documento',
        'numero_documento_hash',
        'nombre_registro',
        'metodo_extraccion',
        'datos_extraidos',
        'porcentaje_coincidencia',
        'detalle_coincidencia',
        'puntuacion_ia',
        'analisis_ia',
        'modelo_ia',
        'evaluado_ia_en',
        'decision',
        'decidido_por',
        'decidido_en',
        'nota',
        'autoriza_ia',
        'consentimiento_ia_en',
        'motivos',
        'recomendacion_ia',
        'intentos_ia',
        'error_ia',
    ];

    protected function casts(): array
    {
        return [
            // Datos personales (número, nacimiento, RH…): cifrados en la base de datos
            'numero_documento' => 'encrypted',
            'datos_extraidos' => 'encrypted:array',
            'detalle_coincidencia' => 'array',
            // Respuesta de Gemini: trae nombres y números leídos de los documentos
            'analisis_ia' => 'encrypted:array',
            'motivos' => 'array',
            'porcentaje_coincidencia' => 'float',
            'puntuacion_ia' => 'float',
            'evaluado_ia_en' => 'datetime',
            'decidido_en' => 'datetime',
            'autoriza_ia' => 'boolean',
            'consentimiento_ia_en' => 'datetime',
        ];
    }

    /** Huella del número de cédula (HMAC con la APP_KEY) para buscar repetidos. */
    public static function huellaNumero(?string $numero): ?string
    {
        $limpio = preg_replace('/\D/', '', (string) $numero);
        return $limpio ? hash_hmac('sha256', $limpio, (string) config('app.key')) : null;
    }

    public function evaluaciones(): HasMany
    {
        return $this->hasMany(EvaluacionIA::class, 'verificacion_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id', 'id');
    }

    /**
     * Enlace firmado (relativo, 30 días) para que la app consulte el estado de la solicitud
     * sin sesión. Solo devuelve el estado, nunca datos personales.
     */
    public function urlEstado(): string
    {
        return URL::temporarySignedRoute('verificacion.estado', now()->addDays(30), ['id' => $this->id], absolute: false);
    }

    /** Resumen del estado para la app: va en la respuesta del registro y del inicio de sesión bloqueado. */
    public function resumenParaApp(): array
    {
        return ['estado' => $this->estado, 'url_estado' => $this->urlEstado()];
    }

    /** El administrador o la IA toma la decisión final. */
    public function decidir(string $estado, string $decision, ?string $decididoPor = null, ?string $nota = null): void
    {
        $this->update([
            'estado' => $estado,
            'decision' => $decision,
            'decidido_por' => $decididoPor,
            'decidido_en' => now(),
            'nota' => $nota,
        ]);
    }
}
