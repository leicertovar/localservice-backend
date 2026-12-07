<?php

namespace App\Services;

use App\Models\Consentimiento;
use App\Models\Usuario;
use Illuminate\Support\Carbon;

/**
 * Términos y Condiciones y Política de Tratamiento de Datos: se escriben en Markdown
 * (resources/legal) y se entregan a la web y a la app como secciones listas para mostrar.
 */
class DocumentosLegales
{
    public const DOCUMENTOS = ['terminos', 'privacidad'];

    public static function version(string $documento): string
    {
        return (string) config("legal.versiones.$documento");
    }

    /**
     * @return array{documento: string, titulo: string, version: string, vigente_desde: string, introduccion: array, secciones: array}
     */
    public static function obtener(string $documento): array
    {
        $version = self::version($documento);
        $markdown = file_get_contents(resource_path("legal/$documento.md"));
        $fecha = Carbon::parse($version)->locale('es')->translatedFormat('j \d\e F \d\e Y');

        $nit = config('legal.nit');
        $telefono = config('legal.telefono');
        $markdown = strtr($markdown, [
            '{{responsable}}' => config('legal.responsable'),
            '{{nit_linea}}' => $nit ? ", NIT $nit" : '',
            '{{domicilio}}' => config('legal.domicilio'),
            '{{correo}}' => config('legal.correo'),
            '{{telefono_linea}}' => $telefono ? "\n- Teléfono: $telefono" : '',
            '{{version}}' => $version,
            '{{fecha}}' => $fecha,
        ]);

        return ['documento' => $documento, 'version' => $version, 'vigente_desde' => $version] + self::convertir($markdown);
    }

    /**
     * Markdown sencillo → título, introducción y secciones con bloques
     * (párrafos y listas con un nivel de sublista).
     */
    private static function convertir(string $markdown): array
    {
        $titulo = '';
        // Grupo 0 = introducción; cada "## " abre una sección nueva
        $grupos = [['titulo' => null, 'bloques' => []]];
        $parrafo = [];

        foreach (preg_split('/\r?\n/', $markdown) as $linea) {
            $g = count($grupos) - 1;
            $ultimo = count($grupos[$g]['bloques']) - 1;
            $esLista = $ultimo >= 0 && $grupos[$g]['bloques'][$ultimo]['tipo'] === 'lista';
            $esTexto = !str_starts_with($linea, '#') && !preg_match('/^\s*- /', $linea) && trim($linea) !== '';

            // Cualquier cosa que no sea texto cierra el párrafo en curso
            if (!$esTexto && $parrafo) {
                $grupos[$g]['bloques'][] = ['tipo' => 'parrafo', 'texto' => implode(' ', $parrafo)];
                $parrafo = [];
                $ultimo++;
                $esLista = false;
            }

            if (str_starts_with($linea, '# ')) {
                $titulo = trim(substr($linea, 2));
            } elseif (str_starts_with($linea, '## ')) {
                $grupos[] = ['titulo' => trim(substr($linea, 3)), 'bloques' => []];
            } elseif (preg_match('/^( {2,}|\t)- (.+)$/', $linea, $m)) {
                if ($esLista) {
                    $items = &$grupos[$g]['bloques'][$ultimo]['items'];
                    $items[count($items) - 1]['subitems'][] = trim($m[2]);
                    unset($items);
                }
            } elseif (str_starts_with($linea, '- ')) {
                if (!$esLista) {
                    $grupos[$g]['bloques'][] = ['tipo' => 'lista', 'items' => []];
                    $ultimo++;
                }
                $grupos[$g]['bloques'][$ultimo]['items'][] = ['texto' => trim(substr($linea, 2)), 'subitems' => []];
            } elseif ($esTexto) {
                $parrafo[] = trim($linea);
            }
        }
        if ($parrafo) {
            $grupos[count($grupos) - 1]['bloques'][] = ['tipo' => 'parrafo', 'texto' => implode(' ', $parrafo)];
        }

        return [
            'titulo' => $titulo,
            'introduccion' => array_shift($grupos)['bloques'],
            'secciones' => $grupos,
        ];
    }

    /** Documentos cuya versión vigente el usuario todavía no ha aceptado. */
    public static function pendientes(Usuario $usuario): array
    {
        return array_values(array_filter(self::DOCUMENTOS, fn ($doc) => !Consentimiento::where('usuario_id', $usuario->id)
            ->where('tipo', $doc)
            ->where('version', self::version($doc))
            ->where('aceptado', true)
            ->exists()));
    }
}
