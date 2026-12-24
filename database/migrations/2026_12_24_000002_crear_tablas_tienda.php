<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('productos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->string('nombre', 120);
            $table->string('categoria', 60);
            $table->text('descripcion')->nullable();
            $table->unsignedInteger('precio');
            $table->unsignedInteger('costo')->nullable();
            $table->unsignedInteger('existencias')->default(0);
            $table->unsignedInteger('existencias_minimas')->default(3);
            $table->string('codigo_barras', 60)->nullable();
            $table->boolean('permite_recoger')->default(true);
            $table->boolean('permite_domicilio')->default(true);
            $table->boolean('esta_activo')->default(true);
            $table->timestamps();
            $table->softDeletes(); // Los pedidos y las facturas anteriores conservan el producto

            $table->index(['usuario_id', 'esta_activo']);
            $table->index('categoria');
        });

        Schema::create('producto_imagenes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->string('ruta');
            $table->unsignedSmallInteger('orden')->default(0);
            $table->timestamps();
        });

        Schema::create('movimientos_inventario', function (Blueprint $table) {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->string('tipo', 15); // entrada | venta | ajuste | devolucion
            $table->integer('cantidad'); // Con signo: las ventas restan
            $table->unsignedInteger('saldo');
            $table->string('nota', 200)->nullable();
            $table->timestamps();

            $table->index(['producto_id', 'created_at']);
        });

        Schema::create('pedidos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('cliente_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignUuid('proveedor_id')->constrained('usuarios')->cascadeOnDelete();
            $table->string('estado', 15)->default('pagado'); // pagado | preparado | en_camino | entregado | cancelado
            $table->string('entrega', 12); // recoger | domicilio
            $table->string('direccion')->nullable();
            $table->string('telefono', 30)->nullable();
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('costo_envio')->default(0);
            $table->unsignedInteger('descuento_puntos')->default(0);
            $table->unsignedInteger('total');
            $table->timestamp('preparado_en')->nullable();
            $table->timestamp('enviado_en')->nullable();
            $table->timestamp('entregado_en')->nullable();
            $table->timestamp('cancelado_en')->nullable();
            $table->timestamps();

            $table->index(['cliente_id', 'created_at']);
            $table->index(['proveedor_id', 'estado']);
        });

        Schema::create('pedido_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('pedidos')->cascadeOnDelete();
            $table->foreignId('producto_id')->nullable()->constrained('productos')->nullOnDelete();
            // Copia del producto en el momento de la compra
            $table->string('nombre', 120);
            $table->unsignedInteger('precio');
            $table->unsignedInteger('cantidad');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_items');
        Schema::dropIfExists('pedidos');
        Schema::dropIfExists('movimientos_inventario');
        Schema::dropIfExists('producto_imagenes');
        Schema::dropIfExists('productos');
    }
};
