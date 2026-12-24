<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perfiles_proveedor', function (Blueprint $table) {
            // Qué ve el proveedor en la barra inferior de la app: su negocio (tienda) o el mapa
            $table->string('pestana_inferior', 10)->default('negocio');
        });
    }

    public function down(): void
    {
        Schema::table('perfiles_proveedor', fn (Blueprint $table) => $table->dropColumn('pestana_inferior'));
    }
};
