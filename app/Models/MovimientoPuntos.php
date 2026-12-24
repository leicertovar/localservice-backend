<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MovimientoPuntos extends Model
{
    protected $table = 'movimientos_puntos';

    protected $fillable = [
        'usuario_id',
        'puntos',
        'motivo',
        'pago_id',
    ];
}
