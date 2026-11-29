<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Desde qué IP llega esta petición, de verdad.
 *
 * ⚠️ **Existe porque `$request->ip()` acá no sirve para decidir nada, y es lo primero que se
 * midió al escribir la lista de IPs permitidas.** Producción está detrás de Cloudflare
 * (`server: cloudflare` en cada respuesta) y corre en Laravel Cloud, y el `TrustProxies` del
 * framework, cuando `laravel_cloud()` es verdadero y no hay configuración propia, confía en
 * `*` → `0.0.0.0/0`. Con TODOS los proxies de confianza, Symfony descarta la cadena entera y
 * devuelve **la primera** entrada de `X-Forwarded-For`, que es justo la que pone el cliente.
 * Medido con la configuración de producción el 2026-11-29:
 *
 *     XFF: «9.9.9.9, 181.10.20.30»   ip() = 9.9.9.9    ips() = 9.9.9.9
 *
 * La IP real —la que vio Cloudflare— ni aparece. Una lista de IPs comparada contra `ip()` se
 * saltea con una cabecera, así que sería peor que no tenerla: en el panel y en el documento
 * se leería como un control.
 *
 * ## De dónde se lee entonces
 *
 * ⚠️ **De `X-Forwarded-For`, contando desde la DERECHA.** Cada proxy le AGREGA la IP del que
 * le habla —Cloudflare lo documenta con ese verbo, *append*, y trae el ejemplo—, así que lo
 * que el cliente manda queda a la izquierda y nunca puede borrar ni mover lo que se agregó
 * después. La entrada que puso Cloudflare es la primera no falsificable, y cuántas hay a su
 * derecha es un dato de la infraestructura: `config('api.proxies_despues_de_cloudflare')`,
 * que explica cómo se mide.
 *
 * ⚠️ **`CF-Connecting-IP` se usa para comprobar, no para decidir.** Es la cabecera que
 * Cloudflare recomienda leer, pero su documentación **no dice** que una enviada por el
 * cliente se reemplace: dice explícitamente que reemplaza `Accept-Encoding` y
 * `X-Forwarded-Proto`, y de ésta no dice nada. Un control de seguridad no se apoya en algo
 * que sólo se da por sabido. Así que si viene y no coincide con lo que dice la cadena, no se
 * elige ninguna de las dos: no se sabe, y no saber es que no pasa.
 *
 * ⚠️ **Lee la cabecera CRUDA y no `ips()`, a propósito.** Así el control no depende de la
 * configuración de proxies de confianza, que es lo que la tarjeta pedía que no lo desarmara
 * en silencio: alguien puede cambiar `trustProxies` mañana y esto sigue mirando lo mismo.
 *
 * ⚠️ **Lo que esto NO cubre**: una petición que llegue a la aplicación sin ningún proxy
 * delante, porque ahí el que llama escribe la cadena entera. Mientras haya un proxy que
 * termine la conexión —Cloudflare, o el balanceador de Laravel Cloud si alguien fuera
 * directo al origen— la última entrada la pone él y no el cliente. Cerrarlo del todo es
 * cosa de la infraestructura (Authenticated Origin Pulls o el firewall del origen), no de
 * la aplicación.
 */
final class IpDeQuienLlama
{
    /** La cadena de proxies. Es la que decide. */
    public const CABECERA_DE_LA_CADENA = 'X-Forwarded-For';

    /** La que Cloudflare agrega, que acá sirve para comprobar la otra. */
    public const CABECERA_DE_CLOUDFLARE = 'CF-Connecting-IP';

    /**
     * La IP real, o null cuando no se puede saber cuál es.
     *
     * Null no es «cualquiera»: es «no sé», y quien decide tiene que tratarlo como un no.
     */
    public static function de(Request $peticion): ?string
    {
        $cadena = self::cadena($peticion);
        $posicion = count($cadena) - 1 - self::proxiesDespuesDeCloudflare();

        if ($posicion < 0 || ! isset($cadena[$posicion])) {
            return null;
        }

        $ip = $cadena[$posicion];

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $deCloudflare = $peticion->header(self::CABECERA_DE_CLOUDFLARE);

        // Las dos fuentes no dicen lo mismo: o alguien está probando, o el número de
        // proxies está mal. En los dos casos la respuesta es que no se sabe.
        if (is_string($deCloudflare) && trim($deCloudflare) !== '' && trim($deCloudflare) !== $ip) {
            return null;
        }

        return $ip;
    }

    /**
     * La cadena tal como vino, sin interpretar.
     *
     * @return list<string>
     */
    public static function cadena(Request $peticion): array
    {
        $cruda = $peticion->header(self::CABECERA_DE_LA_CADENA);

        if (! is_string($cruda) || trim($cruda) === '') {
            return [];
        }

        $partes = array_map(trim(...), explode(',', $cruda));

        return array_values(array_filter($partes, fn (string $parte): bool => $parte !== ''));
    }

    /** Cuántas entradas de la cadena sobran a la derecha. Ver `config/api.php`. */
    public static function proxiesDespuesDeCloudflare(): int
    {
        return max(0, (int) config('api.proxies_despues_de_cloudflare', 0));
    }

    /**
     * Todo lo que hace falta para configurar esto, para escribirlo en el registro.
     *
     * ⚠️ **Es la única forma de medir el número de proxies**, así que va completo y crudo: con
     * la cadena entera, la cabecera de Cloudflare y el `REMOTE_ADDR`, se cuenta a mano. Son
     * IP y nada más —ni cuerpo, ni token, ni cabeceras de más—, y van a un registro del
     * servidor, que es donde ya va la IP del tope de pedidos.
     *
     * @return array<string, mixed>
     */
    public static function comoLlego(Request $peticion): array
    {
        return [
            'x_forwarded_for' => self::cadena($peticion),
            'cf_connecting_ip' => $peticion->header(self::CABECERA_DE_CLOUDFLARE),
            'remote_addr' => $peticion->server->get('REMOTE_ADDR'),
            // ⚠️ A propósito al lado de la de arriba: si son distintas, esta línea es la
            // prueba de por qué `ip()` no se usa acá.
            'request_ip' => $peticion->ip(),
            'proxies_despues_de_cloudflare' => self::proxiesDespuesDeCloudflare(),
        ];
    }
}
