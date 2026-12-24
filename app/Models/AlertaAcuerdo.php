<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertaAcuerdo extends Model
{
    protected $table = 'alertas_acuerdo';

    protected $fillable = [
        'usuario_id',
        'otro_usuario_id',
        'mensaje_id',
        'origen',
        'motivo',
        'fragmento',
        'estado',
        'revisado_por',
        'revisado_en',
    ];

    protected $casts = [
        'revisado_en' => 'datetime',
    ];

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function otroUsuario(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'otro_usuario_id');
    }
}
