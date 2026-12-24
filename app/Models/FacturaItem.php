<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FacturaItem extends Model
{
    public $timestamps = false;

    protected $table = 'factura_items';

    protected $fillable = [
        'factura_id',
        'producto_id',
        'descripcion',
        'tipo',
        'cantidad',
        'precio',
    ];

    public function factura(): BelongsTo
    {
        return $this->belongsTo(Factura::class, 'factura_id');
    }
}
