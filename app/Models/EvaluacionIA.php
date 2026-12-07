<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Una ejecución del agente de IA sobre una verificación (auditoría y comparación de prompts). */
class EvaluacionIA extends Model
{
    protected $table = 'evaluaciones_ia';

    protected $fillable = [
        'verificacion_id', 'modelo', 'version_prompt', 'clave', 'huellas', 'respuesta',
        'puntuacion_modelo', 'puntuacion_final', 'estado_propuesto', 'motivos',
        'tokens_entrada', 'tokens_salida', 'latencia_ms', 'error',
    ];

    protected function casts(): array
    {
        return [
            'huellas' => 'array',
            // Trae nombres y números leídos de los documentos
            'respuesta' => 'encrypted:array',
            'motivos' => 'array',
            'puntuacion_modelo' => 'float',
            'puntuacion_final' => 'float',
        ];
    }

    public function verificacion(): BelongsTo
    {
        return $this->belongsTo(VerificacionProveedor::class, 'verificacion_id');
    }
}
