<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los documentos cifrados pasan del disco a la base de datos: en Railway el worker (otro servicio)
 * no ve el disco del backend web, y los redeploys borran el disco si no hay volumen.
 * "ruta" queda para los documentos antiguos que siguen en disco (documentos:mover-a-bd los trae).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documentos_verificacion', function (Blueprint $table) {
            $table->longText('contenido')->nullable(); // Crypt::encryptString(base64 del archivo)
            $table->string('ruta')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('documentos_verificacion', function (Blueprint $table) {
            $table->dropColumn('contenido');
        });
    }
};
