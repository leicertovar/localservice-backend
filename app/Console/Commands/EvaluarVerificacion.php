<?php

namespace App\Console\Commands;

use App\Models\Usuario;
use App\Models\VerificacionProveedor;
use App\Services\VerificacionIA\AgenteVerificacion;
use App\Services\VerificacionIA\ErrorGemini;
use Illuminate\Console\Command;

/**
 * Evalúa con IA, en el momento, la verificación de un proveedor (por correo o id).
 * Solo para proveedores que autorizaron el análisis con IA. No muestra datos personales.
 */
class EvaluarVerificacion extends Command
{
    protected $signature = 'verificacion:evaluar {proveedor : correo o id del usuario proveedor}';

    protected $description = 'Evalúa con el agente de IA (Gemini) la verificación de un proveedor';

    public function handle(AgenteVerificacion $agente): int
    {
        $valor = $this->argument('proveedor');
        $usuario = Usuario::where('email', $valor)->orWhere('id', preg_match('/^[0-9a-f-]{36}$/i', $valor) ? $valor : null)->first();
        $verificacion = $usuario ? VerificacionProveedor::firstWhere('usuario_id', $usuario->id) : null;

        if (!$verificacion) {
            $this->error('No hay una verificación para ese proveedor.');
            return self::FAILURE;
        }
        if (!AgenteVerificacion::aplica($verificacion)) {
            $this->error('No aplica: el proveedor no autorizó la IA, el modo está apagado o no hay claves de Gemini.');
            return self::FAILURE;
        }

        $this->info('Modo: ' . AgenteVerificacion::modo() . ' · evaluando…');
        try {
            $evaluacion = $agente->evaluar($verificacion);
        } catch (ErrorGemini $e) {
            AgenteVerificacion::registrarFallo($verificacion, $e->getMessage());
            $this->error("La IA no pudo evaluar ({$e->tipo}): {$e->getMessage()}");
            return self::FAILURE;
        }

        $verificacion->refresh();
        $this->table(['Puntaje', 'Propuesto', 'Estado', 'Modelo', 'Clave', 'Tokens', 'Latencia'], [[
            $evaluacion->puntuacion_final,
            $evaluacion->estado_propuesto,
            $verificacion->estado,
            $evaluacion->modelo,
            $evaluacion->clave,
            $evaluacion->tokens_entrada . ' + ' . $evaluacion->tokens_salida,
            $evaluacion->latencia_ms . ' ms',
        ]]);
        foreach ($evaluacion->motivos ?? [] as $motivo) {
            $this->line("  [{$motivo['gravedad']}] {$motivo['codigo']}: {$motivo['descripcion']}");
        }

        return self::SUCCESS;
    }
}
