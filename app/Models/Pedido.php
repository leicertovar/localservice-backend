<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Pedido extends Model
{
    protected $table = 'pedidos';

    protected $fillable = [
        'cliente_id',
        'proveedor_id',
        'estado',
        'entrega',
        'direccion',
        'telefono',
        'subtotal',
        'costo_envio',
        'descuento_puntos',
        'total',
        'preparado_en',
        'enviado_en',
        'entregado_en',
        'cancelado_en',
    ];

    protected $casts = [
        'preparado_en' => 'datetime',
        'enviado_en' => 'datetime',
        'entregado_en' => 'datetime',
        'cancelado_en' => 'datetime',
    ];

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'cliente_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'proveedor_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PedidoItem::class, 'pedido_id');
    }

    public function pago(): HasOne
    {
        return $this->hasOne(Pago::class, 'pedido_id');
    }
}
