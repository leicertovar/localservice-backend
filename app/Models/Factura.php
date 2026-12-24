<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Factura extends Model
{
    protected $table = 'facturas';

    protected $fillable = [
        'proveedor_id',
        'cliente_id',
        'pago_id',
        'consecutivo',
        'tipo',
        'cliente_nombre',
        'cliente_documento',
        'cliente_correo',
        'subtotal',
        'descuento',
        'total',
        'estado',
        'vence_en',
        'nota',
    ];

    protected $casts = [
        'vence_en' => 'date:Y-m-d',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'proveedor_id');
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'cliente_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(FacturaItem::class, 'factura_id');
    }
}
