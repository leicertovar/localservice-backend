<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Intentos de cerrar el trato por fuera: los detecta el chat o los reporta la otra persona
        Schema::create('alertas_acuerdo', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios')->cascadeOnDelete(); // Quien lo propuso
            $table->foreignUuid('otro_usuario_id')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->foreignId('mensaje_id')->nullable()->constrained('mensajes')->nullOnDelete();
            $table->string('origen', 10); // chat | reporte
            $table->string('motivo', 20); // telefono | correo | enlace | cuenta | pago_externo | reporte
            $table->string('fragmento', 500);
            $table->string('estado', 12)->default('pendiente'); // pendiente | confirmada | descartada
            $table->foreignUuid('revisado_por')->nullable()->constrained('usuarios')->nullOnDelete();
            $table->timestamp('revisado_en')->nullable();
            $table->timestamps();

            $table->index(['estado', 'created_at']);
        });

        Schema::create('sanciones', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('usuario_id')->constrained('usuarios')->cascadeOnDelete();
            $table->foreignId('alerta_id')->nullable()->constrained('alertas_acuerdo')->nullOnDelete();
            $table->string('tipo', 15); // aviso | sin_visibilidad | suspension
            $table->string('nota', 500)->nullable();
            $table->timestamp('efecto_hasta')->nullable(); // Fin de la restricción (null en avisos y suspensiones)
            $table->timestamp('caduca_en'); // Deja de contar para la siguiente sanción
            $table->string('estado', 10)->default('activa'); // activa | anulada
            $table->text('apelacion')->nullable();
            $table->timestamp('apelada_en')->nullable();
            $table->string('apelacion_estado', 12)->nullable(); // pendiente | aceptada | rechazada
            $table->timestamps();

            $table->index(['usuario_id', 'estado']);
        });

        Schema::table('mensajes', function (Blueprint $table) {
            // El texto tenía datos de contacto y se guardó con esa parte oculta
            $table->boolean('contacto_oculto')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('mensajes', fn (Blueprint $table) => $table->dropColumn('contacto_oculto'));
        Schema::dropIfExists('sanciones');
        Schema::dropIfExists('alertas_acuerdo');
    }
};
