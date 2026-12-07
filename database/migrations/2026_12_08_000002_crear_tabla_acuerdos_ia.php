<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Acuerdo entre la IA y el administrador (modo sombra): qué recomendó la IA y qué decidió la persona.
 * Sin datos personales ni relación con el usuario, porque el rechazo del administrador elimina la
 * cuenta y con ella la verificación; así la métrica sobrevive.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acuerdos_ia', function (Blueprint $table) {
            $table->id();
            $table->string('recomendacion_ia', 30);
            $table->string('decision_admin', 30);
            $table->decimal('puntuacion_ia', 5, 2)->nullable();
            $table->string('modelo_ia', 100)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acuerdos_ia');
    }
};
