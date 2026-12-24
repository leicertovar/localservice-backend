<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Producto extends Model
{
    use SoftDeletes;

    protected $table = 'productos';

    protected $fillable = [
        'usuario_id',
        'nombre',
        'categoria',
        'descripcion',
        'precio',
        'costo',
        'existencias',
        'existencias_minimas',
        'codigo_barras',
        'permite_recoger',
        'permite_domicilio',
        'esta_activo',
    ];

    protected $casts = [
        'permite_recoger' => 'boolean',
        'permite_domicilio' => 'boolean',
        'esta_activo' => 'boolean',
    ];

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'usuario_id');
    }

    public function imagenes(): HasMany
    {
        return $this->hasMany(ProductoImagen::class, 'producto_id')->orderBy('orden');
    }

    public function movimientos(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class, 'producto_id')->latest('id');
    }

    /** Cambia las existencias y deja el movimiento registrado. Úsalo dentro de una transacción con el producto bloqueado. */
    public function mover(string $tipo, int $cantidad, ?string $nota = null): MovimientoInventario
    {
        $this->existencias = max(0, $this->existencias + $cantidad);
        $this->save();

        return $this->movimientos()->create([
            'tipo' => $tipo, 'cantidad' => $cantidad, 'saldo' => $this->existencias, 'nota' => $nota,
        ]);
    }
}
