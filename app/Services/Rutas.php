<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Camino en carro o moto entre dos puntos, con indicaciones en español (openrouteservice, de HeiGIT).
 * La clave vive aquí: la app nunca la ve. No se guarda ni se registra ninguna ubicación.
 */
class Rutas
{
    /** Hasta dónde se busca una calle alrededor de cada punto. */
    private const RADIO_CALLE_M = 1000;

    /** Errores de openrouteservice que significan "no hay camino entre esos puntos". */
    private const SIN_CAMINO = [2004, 2009, 2010, 2016];

    /** Indicación según el tipo de giro: las frases de openrouteservice en español suenan mal en voz alta ("Camina hacia…"). */
    private const GIROS = [
        0 => 'Gira a la izquierda', 1 => 'Gira a la derecha',
        2 => 'Gira cerrado a la izquierda', 3 => 'Gira cerrado a la derecha',
        4 => 'Gira un poco a la izquierda', 5 => 'Gira un poco a la derecha',
        6 => 'Sigue derecho', 9 => 'Da la vuelta', 11 => 'Avanza',
        12 => 'Mantente a la izquierda', 13 => 'Mantente a la derecha',
    ];

    private const SALIDAS = [1 => 'primera', 'segunda', 'tercera', 'cuarta', 'quinta', 'sexta'];

    /** @return array{distancia_m: float, duracion_s: float, linea: array, pasos: array} */
    public function calcular(float $latDesde, float $lngDesde, float $latHasta, float $lngHasta): array
    {
        $clave = config('services.openrouteservice.clave');
        if (!$clave) {
            Log::warning('Rutas: falta OPENROUTESERVICE_API_KEY.');
            throw new RutaNoDisponible('Las rutas aún no están activas.', 503);
        }

        try {
            $respuesta = Http::withHeaders(['Authorization' => $clave])
                ->accept('application/geo+json, application/json') // con solo application/json responde 406
                ->timeout(12)
                ->post(rtrim(config('services.openrouteservice.url'), '/') . '/v2/directions/driving-car/geojson', [
                    'coordinates' => [[$lngDesde, $latDesde], [$lngHasta, $latHasta]],
                    'radiuses' => [self::RADIO_CALLE_M, self::RADIO_CALLE_M],
                    'language' => 'es',
                    'units' => 'm',
                ]);
        } catch (ConnectionException) {
            throw new RutaNoDisponible('El servicio de rutas no responde. Inténtalo de nuevo en un momento.', 503);
        }

        if ($respuesta->failed()) {
            $codigo = (int) $respuesta->json('error.code');
            if (in_array($codigo, self::SIN_CAMINO, true)) {
                throw new RutaNoDisponible('No encontramos un camino por carretera hasta ese punto.', 422);
            }
            // 401/403: clave inválida o sin cupo del día · 429: demasiadas por minuto
            Log::warning('Rutas: openrouteservice respondió con error.', ['http' => $respuesta->status(), 'codigo' => $codigo]);
            throw new RutaNoDisponible('No pudimos calcular la ruta. Inténtalo de nuevo en un momento.', 503);
        }

        $linea = $respuesta->json('features.0.geometry.coordinates') ?? [];
        $propiedades = $respuesta->json('features.0.properties') ?? [];
        if (count($linea) < 2) {
            throw new RutaNoDisponible('No encontramos un camino por carretera hasta ese punto.', 422);
        }

        return [
            'distancia_m' => (float) ($propiedades['summary']['distance'] ?? 0),
            'duracion_s' => (float) ($propiedades['summary']['duration'] ?? 0),
            // GeoJSON viene como [longitud, latitud]
            'linea' => array_map(fn ($p) => [round($p[1], 6), round($p[0], 6)], $linea),
            'pasos' => array_map(fn ($p) => [
                'texto' => self::texto($p),
                'tipo' => (int) $p['type'],
                'distancia_m' => (float) $p['distance'],
                'duracion_s' => (float) $p['duration'],
                'desde' => (int) $p['way_points'][0],
                'hasta' => (int) $p['way_points'][1],
            ], $propiedades['segments'][0]['steps'] ?? []),
        ];
    }

    private static function texto(array $paso): string
    {
        // "-" es una calle sin nombre; "Calle 6, 40" trae también el número de la vía
        $calle = trim(explode(',', (string) ($paso['name'] ?? ''))[0]);
        $por = in_array($calle, ['', '-'], true) ? '' : " por {$calle}";
        $tipo = (int) $paso['type'];

        return match (true) {
            $tipo === 10 => 'Llegas a tu destino',
            $tipo === 7 => 'En la rotonda, toma la ' . (self::SALIDAS[$paso['exit_number'] ?? 0] ?? 'siguiente') . ' salida' . $por,
            $tipo === 8 => 'Sal de la rotonda' . $por,
            default => (self::GIROS[$tipo] ?? 'Sigue') . $por,
        };
    }
}
