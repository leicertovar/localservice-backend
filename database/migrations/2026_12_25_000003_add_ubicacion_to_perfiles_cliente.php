<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perfiles_cliente', function (Blueprint $table) {
            // gps: la del teléfono (no se guarda aquí); manual: el punto que marcó en el mapa.
            // Vacío: todavía no ha elegido y la app se lo pregunta al entrar.
            $table->string('ubicacion_modo', 10)->nullable();
            $table->decimal('latitud', 10, 7)->nullable();
            $table->decimal('longitud', 10, 7)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('perfiles_cliente', fn (Blueprint $table) => $table->dropColumn(['ubicacion_modo', 'latitud', 'longitud']));
    }
};
