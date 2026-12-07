<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prueba de las autorizaciones de los titulares (Ley 1581 de 2012, art. 9; Decreto 1377 de 2013):
 * qué aceptó cada usuario, qué versión, cuándo y desde dónde. Nunca se edita: cada aceptación o
 * revocación es una fila nueva.
 *
 * Además, la verificación del proveedor guarda si autorizó el análisis con IA.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('consentimientos', function (Blueprint $table) {
            $table->id();
            $table->uuid('usuario_id');
            $table->foreign('usuario_id')->references('id')->on('usuarios')->cascadeOnDelete();
            // terminos · privacidad · datos_sensibles · analisis_ia
            $table->string('tipo', 30);
            $table->string('version', 20)->nullable();
            $table->boolean('aceptado');
            // registro · aviso (nueva versión o cuenta de Google) · verificacion
            $table->string('canal', 30);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamps();
            $table->index(['usuario_id', 'tipo']);
        });

        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->boolean('autoriza_ia')->default(false);
            $table->timestamp('consentimiento_ia_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->dropColumn(['autoriza_ia', 'consentimiento_ia_en']);
        });
        Schema::dropIfExists('consentimientos');
    }
};
