<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Qué ve el cliente en la barra inferior de la app: la tienda o el mapa
        Schema::table('perfiles_cliente', fn (Blueprint $table) => $table->string('pestana_inferior', 10)->default('tienda'));
    }

    public function down(): void
    {
        Schema::table('perfiles_cliente', fn (Blueprint $table) => $table->dropColumn('pestana_inferior'));
    }
};
