<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Qué versión de la app mandó este pedido.
 *
 * ⚠️ **Existe porque faltaba la respuesta a «¿y qué versión corre ese teléfono?».** En
 * noviembre un solo aparato mandó 3.179 ubicaciones de más en 19 horas, y de las 23
 * cabeceras que llegaron ninguna decía la versión: no se podía distinguir un teléfono con
 * un error ya arreglado de uno con un error nuevo. Desde la 2.3.14 las apps mandan
 * `X-App-Version` en cada pedido a la API.
 *
 * ⚠️ **Es dato de afuera, así que se limita y se limpia.** Lo escribe el cliente, no
 * nosotros: un teléfono con la app modificada —o cualquiera con `curl`— puede poner lo que
 * quiera. Va a parar a un registro que después se lee, así que se recorta a 20 caracteres y
 * se queda sólo con lo que puede ser una versión. Null cuando no viene, que es lo que dicen
 * las versiones viejas, y eso ya es una respuesta.
 */
class VersionDeLaApp
{
    public const CABECERA = 'X-App-Version';

    private const LARGO_MAXIMO = 20;

    public static function de(Request $peticion): ?string
    {
        $version = $peticion->header(self::CABECERA);

        if (! is_string($version) || $version === '') {
            return null;
        }

        // Números, puntos, guiones y letras: `2.3.14`, `2.4.0-beta`. Nada más.
        $limpia = preg_replace('/[^0-9A-Za-z.\-]/', '', $version) ?? '';

        return $limpia === '' ? null : mb_substr($limpia, 0, self::LARGO_MAXIMO);
    }

    /**
     * Si esta versión llega al piso que se le pide.
     *
     * ⚠️ **Se compara como versión y no como texto.** `'2.3.9' >= '2.3.14'` es verdadero para
     * PHP, porque compara carácter por carácter y el 9 es mayor que el 1. Para un piso de
     * versión eso es exactamente al revés de lo que hace falta, así que va `version_compare`,
     * que además entiende las prereleases: `2.4.0-beta` es menor que `2.4.0`.
     *
     * ⚠️ **Null no llega a ningún piso.** Es lo que mandan las versiones anteriores a la
     * 2.3.14, que son justo las que un piso quiere sacar de la calle. También es lo que llega
     * de cualquier cosa que no sea la app, y eso tampoco tiene por qué pasar.
     *
     * ⚠️ **Y lo que no se entiende tampoco llega**, a propósito: si la cabecera no empieza con
     * un número, `version_compare` igual devolvería algo —comparando pedazos de texto— y eso
     * sería un piso que a veces deja pasar lo que no entendió. Falla cerrado.
     */
    public static function esAlMenos(?string $version, string $piso): bool
    {
        if ($version === null || preg_match('/^\d+(\.\d+)*/', $version) !== 1) {
            return false;
        }

        return version_compare($version, $piso, '>=');
    }
}
