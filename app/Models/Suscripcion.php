<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Suscripcion extends Model
{
    protected $table = 'suscripciones';

    protected $fillable = [
        'usuario_id',
        'plan',
        'periodo',
        'precio',
        'estado',
        'inicia_en',
        'vence_en',
        'es_demo',
    ];

    protected $casts = [
        'inicia_en' => 'datetime',
        'vence_en' => 'datetime',
        'es_demo' => 'boolean',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }
}
