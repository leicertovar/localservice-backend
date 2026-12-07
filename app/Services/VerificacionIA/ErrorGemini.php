<?php

namespace App\Services\VerificacionIA;

use RuntimeException;

/** Falla de una llamada a Gemini, con el tipo para decidir si vale la pena reintentar. */
class ErrorGemini extends RuntimeException
{
    /** Sin conexión, sin cuota o error del servidor en todas las claves: se reintenta más tarde. */
    public const TEMPORAL = 'temporal';
    /** El contenido fue bloqueado por los filtros de seguridad. */
    public const BLOQUEADO = 'bloqueado';
    /** La respuesta no es el JSON esperado. */
    public const RESPUESTA = 'respuesta';
    /** La petición está mal formada (400): reintentar no sirve. */
    public const PETICION = 'peticion';
    /** No hay claves configuradas. */
    public const CONFIGURACION = 'configuracion';

    public function __construct(string $mensaje, public readonly string $tipo)
    {
        parent::__construct($mensaje);
    }

    public function esTemporal(): bool
    {
        return $this->tipo === self::TEMPORAL;
    }
}
