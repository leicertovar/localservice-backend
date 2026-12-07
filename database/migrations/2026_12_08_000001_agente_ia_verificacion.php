<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Agente de IA (Gemini) para verificar proveedores:
 * - estados con los nombres de la historia de usuario (pendiente, verificado, revision_manual, rechazado);
 * - motivos que verá el administrador, intentos y error de la IA, y lo que la IA habría decidido (modo sombra);
 * - el análisis de la IA pasa a guardarse cifrado (trae nombres y números de los documentos);
 * - tabla evaluaciones_ia: una fila por ejecución, para explicar cada decisión y comparar prompts.
 */
return new class extends Migration
{
    private const ESTADOS = [
        'pendiente_ia' => 'pendiente',
        'aprobada' => 'verificado',
        'revision_admin' => 'revision_manual',
        'rechazada' => 'rechazado',
    ];

    public function up(): void
    {
        foreach (self::ESTADOS as $antes => $ahora) {
            DB::table('verificaciones_proveedor')->where('estado', $antes)->update(['estado' => $ahora]);
        }

        // json → texto cifrado: se descarta el contenido anterior (estaba vacío, la IA no existía)
        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->dropColumn('analisis_ia');
        });

        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->string('estado', 30)->default('revision_manual')->change();
            $table->text('analisis_ia')->nullable();
            // [{codigo, descripcion, gravedad: baja|media|alta}]
            $table->json('motivos')->nullable();
            // Estado que propuso la IA (en modo sombra no se aplica; sirve para medir el acuerdo)
            $table->string('recomendacion_ia', 30)->nullable();
            $table->unsignedSmallInteger('intentos_ia')->default(0);
            $table->text('error_ia')->nullable();
        });

        Schema::create('evaluaciones_ia', function (Blueprint $table) {
            $table->id();
            $table->foreignId('verificacion_id')->constrained('verificaciones_proveedor')->cascadeOnDelete();
            $table->string('modelo', 100);
            $table->string('version_prompt', 20);
            // Qué clave respondió (1, 2…): nunca la clave
            $table->unsignedTinyInteger('clave')->nullable();
            // {tipo: sha256} de los archivos enviados
            $table->json('huellas');
            // Respuesta completa de Gemini, cifrada (datos personales)
            $table->text('respuesta')->nullable();
            $table->decimal('puntuacion_modelo', 5, 2)->nullable();
            $table->decimal('puntuacion_final', 5, 2)->nullable();
            $table->string('estado_propuesto', 30)->nullable();
            $table->json('motivos')->nullable();
            $table->unsignedInteger('tokens_entrada')->nullable();
            $table->unsignedInteger('tokens_salida')->nullable();
            $table->unsignedInteger('latencia_ms')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index('verificacion_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evaluaciones_ia');

        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->dropColumn(['analisis_ia', 'motivos', 'recomendacion_ia', 'intentos_ia', 'error_ia']);
        });
        Schema::table('verificaciones_proveedor', function (Blueprint $table) {
            $table->json('analisis_ia')->nullable();
            $table->string('estado', 30)->default('revision_admin')->change();
        });

        foreach (self::ESTADOS as $antes => $ahora) {
            DB::table('verificaciones_proveedor')->where('estado', $ahora)->update(['estado' => $antes]);
        }
    }
};
