<?php

namespace App\Jobs;

use App\Models\VerificacionProveedor;
use App\Services\VerificacionIA\AgenteVerificacion;
use App\Services\VerificacionIA\ErrorGemini;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Evalúa con IA la verificación de un proveedor, en segundo plano (Gemini tarda entre 5 y 30 s).
 * Si falla por un error temporal (sin cuota en ninguna clave, sin conexión) se reintenta; si se
 * agotan los intentos, o el error no es temporal, el caso pasa a revisión manual.
 */
class EvaluarProveedorConIA implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    // Hasta 2 modelos × 60 s cada uno, más la lectura de los documentos
    public int $timeout = 150; // 2 modelos × 60 s + margen; menor que retry_after de la cola (180)

    public function __construct(public int $verificacionId) {}

    /** Segundos entre intentos. */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    /**
     * Despacha la evaluación. Con la cola "sync" (desarrollo local) corre después de enviar la
     * respuesta, para no hacer esperar al registro; en producción va a la cola del worker.
     */
    public static function encolar(VerificacionProveedor $verificacion): void
    {
        if (config('queue.default') === 'sync') {
            self::dispatchAfterResponse($verificacion->id);
        } else {
            self::dispatch($verificacion->id)->afterCommit();
        }
    }

    public function handle(AgenteVerificacion $agente): void
    {
        $verificacion = VerificacionProveedor::find($this->verificacionId);
        if (!$verificacion || !AgenteVerificacion::aplica($verificacion)) {
            return;
        }

        try {
            $agente->evaluar($verificacion);
        } catch (ErrorGemini $e) {
            // Sin cola real (después de la respuesta) no hay reintentos: se resuelve ya
            $sinReintentos = $this->job === null || $this->attempts() >= $this->tries;
            if ($e->esTemporal() && !$sinReintentos) {
                throw $e;
            }
            AgenteVerificacion::registrarFallo($verificacion, $e->getMessage());
        } catch (\RuntimeException $e) {
            // Documento ausente o imposible de descifrar: reintentar no lo arregla
            if (!str_starts_with($e->getMessage(), 'Documento ')) {
                throw $e;
            }
            AgenteVerificacion::registrarFallo($verificacion, $e->getMessage());
        }
    }

    /** Se agotaron los intentos o el job falló por otra causa. */
    public function failed(?Throwable $e): void
    {
        $verificacion = VerificacionProveedor::find($this->verificacionId);
        if ($verificacion) {
            AgenteVerificacion::registrarFallo($verificacion, $e?->getMessage() ?? 'Error desconocido');
        }
    }
}
