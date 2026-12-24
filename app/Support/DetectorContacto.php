<?php

namespace App\Support;

/**
 * Encuentra y oculta datos de contacto o de pago en el chat antes de cerrar el trato.
 * Solo mira el texto: no guarda nada ni decide sanciones.
 */
class DetectorContacto
{
    public const OCULTO = '•••';

    private const PATRONES = [
        'correo' => '/[\w.+-]+\s*(?:@|\(at\)|\barroba\b)\s*[\w-]+\s*(?:\.|\bpunto\b)\s*[a-z]{2,}/iu',
        'enlace' => '/\b(?:https?:\/\/|www\.|wa\.me\/|t\.me\/|instagram\.com|facebook\.com)\S*/iu',
        // Celular colombiano (3xx xxx xxxx) o fijo con indicativo (60x xxx xxxx), con separadores
        'telefono' => '/(?<!\d)(?:\+?\s*57[\s.-]*)?(?:3\d{2}|60\d)(?:[\s.\-()]*\d){7}(?!\d)/u',
        // Número largo junto a una palabra de banco o billetera
        'cuenta' => '/\b(?:nequi|daviplata|bancolombia|davivienda|bre-?b|cuenta|ahorros)\b[^\d\n]{0,30}\d[\d\s.-]{6,}\d/iu',
    ];

    private const PAGO_EXTERNO = '/\b(?:(?:por|desde)\s+(?:fuera|aparte)(?:\s+de\s+la\s+app)?|sin\s+la\s+app|(?:me\s+)?pag\w*\s+(?:en\s+)?efectivo|(?:me\s+)?transfi\w+\s+(?:directo|a\s+mi))\b/iu';

    /** ['texto' => 'Mi número es •••', 'motivos' => ['telefono'], 'fragmento' => '312 456 7890'] */
    public static function revisar(string $texto): array
    {
        $motivos = [];
        $fragmentos = [];
        // "tres uno dos..." también es un número
        $numeros = ['cero' => 0, 'uno' => 1, 'dos' => 2, 'tres' => 3, 'cuatro' => 4, 'cinco' => 5, 'seis' => 6, 'siete' => 7, 'ocho' => 8, 'nueve' => 9];
        $palabra = '(?:' . implode('|', array_keys($numeros)) . ')';
        $limpio = preg_replace_callback("/\b{$palabra}(?:[\s,.-]+{$palabra}){6,}\b/iu", function ($m) use (&$motivos, &$fragmentos) {
            $motivos[] = 'telefono';
            $fragmentos[] = $m[0];

            return self::OCULTO;
        }, $texto);

        foreach (self::PATRONES as $motivo => $patron) {
            $limpio = preg_replace_callback($patron, function ($m) use ($motivo, &$motivos, &$fragmentos) {
                $motivos[] = $motivo;
                $fragmentos[] = $m[0];

                return self::OCULTO;
            }, $limpio);
        }
        // Proponer pagar por fuera se avisa, pero no se borra: el texto no revela datos
        if (preg_match(self::PAGO_EXTERNO, $texto, $m)) {
            $motivos[] = 'pago_externo';
            $fragmentos[] = $m[0];
        }

        return [
            'texto' => $limpio,
            'motivos' => array_values(array_unique($motivos)),
            'fragmento' => mb_substr(implode(' / ', $fragmentos), 0, 500),
        ];
    }
}
