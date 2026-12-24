<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pago extends Model
{
    /** El código solo lo ve el cliente: se agrega a mano en sus respuestas. */
    protected $hidden = ['codigo_cierre', 'intentos_codigo'];

    protected $table = 'pagos';

    protected $fillable = [
        'cliente_id',
        'proveedor_id',
        'solicitud_id',
        'pedido_id',
        'monto',
        'descuento_puntos',
        'porcentaje_comision',
        'comision',
        'neto_proveedor',
        'metodo',
        'estado',
        'codigo_cierre',
        'intentos_codigo',
        'es_demo',
        'liberado_en',
        'reembolsado_en',
    ];

    protected $casts = [
        'porcentaje_comision' => 'float',
        'es_demo' => 'boolean',
        'liberado_en' => 'datetime',
        'reembolsado_en' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'cliente_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'proveedor_id');
    }

    public function solicitud(): BelongsTo
    {
        return $this->belongsTo(SolicitudServicio::class, 'solicitud_id');
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class, 'pedido_id');
    }
}
