<?php

namespace App\Services;

use App\Mail\ProveedorAprobadoMail;
use App\Mail\ProveedorNoVerificadoMail;
use App\Models\Usuario;
use App\Models\VerificacionProveedor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Efectos de cada decisión sobre un proveedor, la tome el administrador o el agente de IA.
 * Devuelven si el correo se pudo despachar (y el error si no).
 */
class DecisionesVerificacion
{
    /**
     * Verificado: activa la cuenta y la insignia del perfil, registra la decisión y envía el correo.
     *
     * @param string $decision 'admin' o 'automatica'
     * @return array{enviado: bool, error: ?string}
     */
    public static function aprobar(Usuario $usuario, string $decision, ?string $decididoPor = null, ?string $nota = null): array
    {
        $usuario->esta_aprobado = true;
        $usuario->save();

        $verificacion = VerificacionProveedor::firstWhere('usuario_id', $usuario->id);
        if ($decision === 'admin') {
            self::registrarAcuerdo($verificacion, VerificacionProveedor::VERIFICADO);
        }
        $verificacion?->decidir(VerificacionProveedor::VERIFICADO, $decision, $decididoPor, $nota);

        if ($usuario->perfilProveedor) {
            $usuario->perfilProveedor->esta_verificado = true;
            $usuario->perfilProveedor->save();
        }

        return self::enviar($usuario->email, new ProveedorAprobadoMail($usuario), 'proveedor aprobado');
    }

    /**
     * Rechazado por la IA: la cuenta queda bloqueada (no se elimina, el administrador puede
     * revertirlo) y el proveedor recibe un correo con un motivo genérico.
     *
     * @return array{enviado: bool, error: ?string}
     */
    public static function rechazarAutomaticamente(Usuario $usuario, ?string $nota = null): array
    {
        $usuario->esta_aprobado = false;
        $usuario->save();

        VerificacionProveedor::firstWhere('usuario_id', $usuario->id)
            ?->decidir(VerificacionProveedor::RECHAZADO, 'automatica', null, $nota);

        return self::enviar($usuario->email, new ProveedorNoVerificadoMail($usuario->nombre), 'proveedor no verificado');
    }

    /** Guarda qué recomendó la IA frente a lo que decidió el administrador (sin datos personales). */
    public static function registrarAcuerdo(?VerificacionProveedor $verificacion, string $decisionAdmin): void
    {
        if (!$verificacion?->recomendacion_ia) {
            return;
        }
        DB::table('acuerdos_ia')->insert([
            'recomendacion_ia' => $verificacion->recomendacion_ia,
            'decision_admin' => $decisionAdmin,
            'puntuacion_ia' => $verificacion->puntuacion_ia,
            'modelo_ia' => $verificacion->modelo_ia,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private static function enviar(string $correo, $mensaje, string $descripcion): array
    {
        try {
            Mail::to($correo)->send($mensaje);
            return ['enviado' => true, 'error' => null];
        } catch (\Throwable $e) {
            Log::error("Fallo al despachar correo de $descripcion: " . $e->getMessage());
            return ['enviado' => false, 'error' => $e->getMessage()];
        }
    }
}
