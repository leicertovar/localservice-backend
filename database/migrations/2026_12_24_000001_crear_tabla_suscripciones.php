<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Planes de los proveedores (Base, Impulso, Negocio, Equipo). Sus reglas están en config/planes.php
        Schema::create('suscripciones', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->string('plan', 20);
            $table->string('periodo', 10)->default('mensual'); // mensual | anual
            $table->unsignedInteger('precio')->default(0);
            $table->string('estado', 15)->default('activa'); // activa | cancelada | reemplazada
            $table->timestamp('inicia_en');
            $table->timestamp('vence_en');
            $table->boolean('es_demo')->default(true); // Todavía no hay pasarela de pagos
            $table->timestamps();

            $table->index(['usuario_id', 'estado']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('suscripciones');
    }
};
