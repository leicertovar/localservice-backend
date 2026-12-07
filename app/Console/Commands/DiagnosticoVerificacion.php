<?php

namespace App\Console\Commands;

use App\Http\Controllers\AdminVerificacionController;
use App\Models\DocumentoVerificacion;
use App\Models\VerificacionProveedor;
use App\Services\DocumentosCifrados;
use App\Services\VerificacionIA\AgenteVerificacion;
use App\Services\VerificacionIA\ClienteGemini;
use Illuminate\Console\Command;

/**
 * Revisa, en el servicio donde se ejecute (web o worker), todo lo que necesita el agente de IA:
 * modo, cola, claves, acceso a los documentos cifrados y una llamada mínima a Gemini.
 * No imprime claves ni datos personales.
 */
class DiagnosticoVerificacion extends Command
{
    protected $signature = 'verificacion:diagnostico {--sin-gemini : no hace la llamada de prueba a Gemini}';

    protected $description = 'Diagnostica la configuración del agente de IA de verificación en este servidor';

    private bool $todoBien = true;

    public function handle(): int
    {
        $modo = AgenteVerificacion::modo();
        $this->linea($modo !== AgenteVerificacion::MODO_APAGADO, "Modo: $modo", 'El agente está apagado (VERIFICACION_MODO=apagado).');

        $cola = config('queue.default');
        $this->linea($cola !== 'sync', "Cola: $cola", 'Cola "sync": la evaluación corre dentro del proceso web, sin reintentos. En producción usa QUEUE_CONNECTION=database y un worker.', advertencia: true);
        if ($cola === 'database') {
            $pendientes = \DB::table('jobs')->count();
            $fallidos = \Schema::hasTable('failed_jobs') ? \DB::table('failed_jobs')->count() : 0;
            $this->linea($pendientes < 5, "Trabajos en cola: $pendientes · fallidos: $fallidos",
                "Hay $pendientes trabajos esperando: ¿está corriendo el worker (php artisan queue:work)?", advertencia: true);
        }

        $claves = count(config('services.gemini.claves', []));
        $this->linea($claves > 0, "Claves de Gemini: $claves", 'No hay GEMINI_API_KEY en este servicio.');
        if ($claves === 1) {
            $this->warn('   · Solo hay una clave: agrega GEMINI_API_KEY_2 para repartir la cuota.');
        }
        $this->line('   · Modelos: ' . implode(' → ', array_merge([config('services.gemini.modelo')], (array) config('services.gemini.respaldos', []))));

        // Documentos: ¿este servidor puede leer los archivos cifrados de los registros?
        $documento = DocumentoVerificacion::orderByDesc('id')->first();
        if (!$documento) {
            $this->line('   · Aún no hay documentos cifrados para probar la lectura.');
        } else {
            try {
                DocumentosCifrados::leer($documento);
                $this->linea(true, 'Lectura de documentos: el último documento se lee y descifra bien');
            } catch (\Throwable $e) {
                $this->linea(false, '', $e->getMessage() . "\n     → " . AdminVerificacionController::explicarError($e->getMessage()));
            }
        }

        // Últimos fallos registrados
        $fallos = VerificacionProveedor::whereNotNull('error_ia')->orderByDesc('updated_at')->limit(3)->get(['id', 'error_ia', 'updated_at']);
        foreach ($fallos as $f) {
            $this->warn("   · Verificación {$f->id} ({$f->updated_at}): " . mb_substr($f->error_ia, 0, 160));
        }

        if ($claves > 0 && !$this->option('sin-gemini')) {
            try {
                $r = (new ClienteGemini())->generar(
                    'Responde solo con el JSON pedido.',
                    [['text' => 'Devuelve {"ok": true}.']],
                    ['type' => 'object', 'properties' => ['ok' => ['type' => 'boolean']], 'required' => ['ok']],
                );
                $this->linea(true, "Gemini responde: modelo {$r['modelo']}, clave {$r['clave']}, {$r['latencia_ms']} ms");
            } catch (\Throwable $e) {
                $this->linea(false, '', 'Gemini: ' . mb_substr($e->getMessage(), 0, 300) . "\n     → " . AdminVerificacionController::explicarError($e->getMessage()));
            }
        }

        $this->newLine();
        $this->todoBien ? $this->info('Todo listo en este servidor.') : $this->error('Hay problemas: revisa las líneas marcadas con ✗.');
        return $this->todoBien ? self::SUCCESS : self::FAILURE;
    }

    private function linea(bool $ok, string $bien, string $mal = '', bool $advertencia = false): void
    {
        if ($ok) {
            $this->line("<fg=green>✓</> $bien");
            return;
        }
        if ($advertencia) {
            $this->line("<fg=yellow>!</> $mal");
            return;
        }
        $this->todoBien = false;
        $this->line("<fg=red>✗</> $mal");
    }
}
