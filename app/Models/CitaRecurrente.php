<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CitaRecurrente extends Model
{
    protected $table = 'citas_recurrentes';

    protected $fillable = [
        'cliente_id',
        'proveedor_id',
        'servicio_id',
        'solicitud_origen_id',
        'cada_dias',
        'proxima_fecha',
        'activa',
    ];

    protected $casts = [
        'proxima_fecha' => 'date:Y-m-d',
        'activa' => 'boolean',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'cliente_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'proveedor_id');
    }

    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Servicio::class, 'servicio_id');
    }

    public function origen(): BelongsTo
    {
        return $this->belongsTo(SolicitudServicio::class, 'solicitud_origen_id');
    }
}
