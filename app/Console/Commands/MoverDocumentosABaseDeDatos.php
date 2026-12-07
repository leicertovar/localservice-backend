<?php

namespace App\Console\Commands;

use App\Models\DocumentoVerificacion;
use App\Services\DocumentosCifrados;
use Illuminate\Console\Command;

/**
 * Pasa a la base de datos los documentos de verificación que siguen en el disco del servidor.
 * Correrlo en el servicio WEB de Railway (el que tiene los archivos), una sola vez tras el deploy.
 */
class MoverDocumentosABaseDeDatos extends Command
{
    protected $signature = 'documentos:mover-a-bd';

    protected $description = 'Mueve los documentos cifrados del disco a la base de datos';

    public function handle(): int
    {
        $movidos = $perdidos = 0;
        DocumentoVerificacion::select(DocumentoVerificacion::LIGERAS)->whereNull('contenido')->whereNotNull('ruta')
            ->orderBy('id')
            ->each(function (DocumentoVerificacion $doc) use (&$movidos, &$perdidos) {
                $doc = DocumentoVerificacion::find($doc->id);
                DocumentosCifrados::moverABaseDeDatos($doc) ? $movidos++ : $perdidos++;
            });

        $this->info("Movidos a la base de datos: $movidos.");
        if ($perdidos) {
            $this->warn("$perdidos documentos ya no están en el disco de este servidor (un redeploy sin volumen los borró). Esos proveedores deben volver a subirlos o revisarse a mano.");
        }
        return self::SUCCESS;
    }
}
