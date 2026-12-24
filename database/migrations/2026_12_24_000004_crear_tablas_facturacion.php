<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('facturas', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('proveedor_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignUuid('cliente_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->foreignId('pago_id')->nullable()->unique()->constrained('pagos')->nullOnDelete();
            $table->unsignedInteger('consecutivo'); // Propio de cada proveedor
            $table->string('tipo', 15)->default('recibo'); // recibo | electronica (demostración, sin envío a la DIAN)
            $table->string('cliente_nombre', 150);
            $table->string('cliente_documento', 30)->nullable();
            $table->string('cliente_correo', 150)->nullable();
            $table->unsignedInteger('subtotal');
            $table->unsignedInteger('descuento')->default(0);
            $table->unsignedInteger('total');
            $table->string('estado', 12)->default('pendiente'); // pendiente | pagada | anulada
            $table->date('vence_en')->nullable();
            $table->string('nota', 300)->nullable();
            $table->timestamps();

            $table->unique(['proveedor_id', 'consecutivo']);
        });

        Schema::create('factura_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('factura_id')->constrained('facturas')->cascadeOnDelete();
            $table->foreignId('producto_id')->nullable()->constrained('productos')->nullOnDelete();
            $table->string('descripcion', 150);
            $table->string('tipo', 10)->default('servicio'); // servicio | producto
            $table->unsignedInteger('cantidad')->default(1);
            $table->unsignedInteger('precio');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('factura_items');
        Schema::dropIfExists('facturas');
    }
};
