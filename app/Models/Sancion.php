<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sancion extends Model
{
    protected $table = 'sanciones';

    protected $fillable = [
        'usuario_id',
        'alerta_id',
        'tipo',
        'nota',
        'efecto_hasta',
        'caduca_en',
        'estado',
        'apelacion',
        'apelada_en',
        'apelacion_estado',
    ];

    protected $casts = [
        'efecto_hasta' => 'datetime',
        'caduca_en' => 'datetime',
        'apelada_en' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function alerta(): BelongsTo
    {
        return $this->belongsTo(AlertaAcuerdo::class, 'alerta_id');
    }
}
