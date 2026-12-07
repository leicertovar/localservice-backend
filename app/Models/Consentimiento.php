<?php

namespace App\Models;

use App\Services\DocumentosLegales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** Autorización (o revocación) de un titular: prueba del consentimiento según la Ley 1581 de 2012. */
class Consentimiento extends Model
{
    protected $table = 'consentimientos';

    protected $fillable = ['usuario_id', 'tipo', 'version', 'aceptado', 'canal', 'ip', 'user_agent'];

    protected $casts = ['aceptado' => 'boolean'];

    /** Registra una autorización con la versión vigente del documento (si es uno de los legales). */
    public static function registrar(Usuario $usuario, string $tipo, bool $aceptado, string $canal, ?Request $request = null): self
    {
        return self::create([
            'usuario_id' => $usuario->id,
            'tipo' => $tipo,
            'version' => in_array($tipo, DocumentosLegales::DOCUMENTOS, true) ? DocumentosLegales::version($tipo) : null,
            'aceptado' => $aceptado,
            'canal' => $canal,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
        ]);
    }
}
