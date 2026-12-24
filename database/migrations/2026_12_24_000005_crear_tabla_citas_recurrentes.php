<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // "Repetir cada 15 días": la cita se prepara sola con el mismo precio y el cliente la confirma
        Schema::create('citas_recurrentes', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('cliente_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignUuid('proveedor_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('servicio_id')->nullable()->constrained('servicios')->nullOnDelete();
            $table->foreignId('solicitud_origen_id')->nullable()->constrained('solicitudes_servicio')->nullOnDelete();
            $table->unsignedSmallInteger('cada_dias');
            $table->date('proxima_fecha');
            $table->boolean('activa')->default(true);
            $table->timestamps();

            $table->index(['activa', 'proxima_fecha']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('citas_recurrentes');
    }
};
