<?php

namespace App\Services;

use App\Models\DocumentoVerificacion;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Documentos de verificación del proveedor guardados cifrados.
 *
 * - Se cifran con Crypt (AES-256-CBC + MAC, clave APP_KEY) antes de escribirlos.
 * - Se guardan en la base de datos (columna "contenido"), así los lee también el worker, que en
 *   Railway es otro servicio sin acceso al disco del backend. Los antiguos siguen en el disco
 *   privado ("ruta") hasta moverlos con `php artisan documentos:mover-a-bd`.
 * - El administrador los ve con un enlace firmado y temporal (DocumentoVerificacion::urlFirmada).
 *
 * Importante: si cambia la APP_KEY, los documentos ya guardados no se pueden descifrar.
 */
class DocumentosCifrados
{
    private const DISCO = 'local';
    private const CARPETA = 'documentos-verificacion';

    public static function guardar(UploadedFile $archivo, string $usuarioId, string $tipo): DocumentoVerificacion
    {
        return self::guardarContenido(
            (string) file_get_contents($archivo->getRealPath()),
            $archivo->getMimeType() ?: 'application/octet-stream',
            mb_substr($archivo->getClientOriginalName(), 0, 200),
            $usuarioId,
            $tipo
        );
    }

    public static function guardarContenido(string $contenido, string $mime, ?string $nombre, string $usuarioId, string $tipo): DocumentoVerificacion
    {
        return DocumentoVerificacion::create([
            'usuario_id' => $usuarioId,
            'tipo' => $tipo,
            'ruta' => null,
            'contenido' => Crypt::encryptString(base64_encode($contenido)),
            'mime' => $mime,
            'nombre_original' => $nombre,
            'tamano' => strlen($contenido),
            'sha256' => hash('sha256', $contenido),
        ]);
    }

    /** Contenido original (descifrado). */
    public static function leer(DocumentoVerificacion $documento): string
    {
        if ($documento->contenido === null && $documento->ruta === null) {
            $documento->refresh(); // se cargó sin la columna "contenido"
        }
        if ($documento->contenido !== null) {
            try {
                return base64_decode(Crypt::decryptString($documento->contenido));
            } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
                throw new \RuntimeException("Documento ilegible: no se pudo descifrar '{$documento->tipo}' (¿APP_KEY distinta entre servicios?).", 0, $e);
            }
        }

        $disco = Storage::disk(self::DISCO);
        if (!$documento->ruta || !$disco->exists($documento->ruta)) {
            // Pasa si el worker corre en otro servicio/contenedor, o si un redeploy borró el disco
            throw new \RuntimeException("Documento no encontrado: el archivo cifrado de '{$documento->tipo}' no existe en el disco de este servidor.");
        }
        try {
            return Crypt::decryptString($disco->get($documento->ruta));
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            throw new \RuntimeException("Documento ilegible: no se pudo descifrar '{$documento->tipo}' (¿APP_KEY distinta entre servicios?).", 0, $e);
        }
    }

    /**
     * Mueve un documento antiguo del disco a la base de datos. Devuelve false si el archivo ya no
     * está en este servidor.
     */
    public static function moverABaseDeDatos(DocumentoVerificacion $documento): bool
    {
        if ($documento->contenido !== null) {
            return true;
        }
        $disco = Storage::disk(self::DISCO);
        if (!$documento->ruta || !$disco->exists($documento->ruta)) {
            return false;
        }
        $original = Crypt::decryptString($disco->get($documento->ruta));
        $documento->update(['contenido' => Crypt::encryptString(base64_encode($original))]);
        $disco->delete($documento->ruta);
        return true;
    }

    /** Borra del disco todos los documentos de un usuario (al rechazarlo o eliminar su cuenta). */
    public static function eliminarDeUsuario(string $usuarioId): void
    {
        Storage::disk(self::DISCO)->deleteDirectory(self::CARPETA . '/' . $usuarioId);
    }
}
