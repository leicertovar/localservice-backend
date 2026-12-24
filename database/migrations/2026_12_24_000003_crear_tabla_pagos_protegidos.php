<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Pago protegido (demostración): el dinero queda retenido hasta que el cliente confirma o da su código
        Schema::create('pagos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('cliente_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignUuid('proveedor_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('solicitud_id')->nullable()->unique()->constrained('solicitudes_servicio')->cascadeOnDelete();
            $table->foreignId('pedido_id')->nullable()->unique()->constrained('pedidos')->cascadeOnDelete();
            $table->unsignedInteger('monto');
            $table->unsignedInteger('descuento_puntos')->default(0);
            $table->decimal('porcentaje_comision', 5, 2);
            $table->unsignedInteger('comision');
            $table->unsignedInteger('neto_proveedor');
            $table->string('metodo', 20); // pse | nequi | tarjeta
            $table->string('estado', 15)->default('retenido'); // retenido | liberado | reembolsado
            $table->string('codigo_cierre', 4);
            $table->unsignedTinyInteger('intentos_codigo')->default(0);
            $table->boolean('es_demo')->default(true);
            $table->timestamp('liberado_en')->nullable();
            $table->timestamp('reembolsado_en')->nullable();
            $table->timestamps();

            $table->index(['proveedor_id', 'estado']);
        });

        Schema::create('movimientos_puntos', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->integer('puntos'); // Con signo: los canjes restan
            $table->string('motivo', 120);
            $table->foreignId('pago_id')->nullable()->constrained('pagos')->nullOnDelete();
            $table->timestamps();

            $table->index('usuario_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('movimientos_puntos');
        Schema::dropIfExists('pagos');
    }
};
