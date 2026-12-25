<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Foto ancha que encabeza el perfil público del proveedor (web y app)
        Schema::table('perfiles_proveedor', fn (Blueprint $table) => $table->string('foto_portada')->nullable());
    }

    public function down(): void
    {
        Schema::table('perfiles_proveedor', fn (Blueprint $table) => $table->dropColumn('foto_portada'));
    }
};
