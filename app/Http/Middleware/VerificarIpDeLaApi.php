<?php

namespace App\Http\Middleware;

use App\Support\IpDeQuienLlama;
use App\Support\IpsPermitidas;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Deja pasar la credencial de integración sólo desde las IP que esa cuenta tenga cargadas.
 *
 * Sin lista no hay control: pasa, como siempre. El por qué del control está en
 * `App\Support\IpsPermitidas` y de dónde se lee la IP —que es la mitad difícil— en
 * `App\Support\IpDeQuienLlama`.
 *
 * ⚠️ **Va DESPUÉS de `auth:sanctum`**, y tiene que ser así: la lista es de la cuenta, así que
 * antes de autenticar no hay lista que mirar. Puesto antes dejaría pasar todo en silencio, que
 * es la peor forma de fallar que tiene un control de este tipo.
 *
 * ⚠️ **Rechaza con 403 y no con 401.** Un 401 dice «tu credencial no sirve» y manda al
 * tercero a regenerarla, que no arregla nada y encima revoca la que tenía: la credencial está
 * bien, lo que no está autorizado es el lugar desde donde llama. El 403 sale con el formato
 * `{error, code}` del resto de la API porque `abort(403, ...)` pasa por
 * `ErroresDeLaApiDeIntegracion`, igual que el de `VerificarRol`.
 *
 * ⚠️ **Y el rechazo queda registrado, con la IP.** Es lo único que distingue «se mudaron de
 * servidor» de «alguien más tiene el token», que son el caso aburrido y el caso grave con la
 * misma pinta. Va con el id y el nombre del token además del de la cuenta: una cuenta puede
 * tener el de producción y el de prueba, y saber cuál de los dos se está usando desde otro
 * lado es la diferencia entre revocar uno y cortarle la integración al tercero. Hay
 * precedente: el `ThrottleRequestsException` de `bootstrap/app.php` loguea por este mismo
 * motivo.
 */
class VerificarIpDeLaApi
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $peticion, Closure $next): Response
    {
        /*
         * ⚠️ **Sin comprobar que haya cuenta ni token, y es la contracara de ir después de
         * `auth:sanctum`**: ahí la petición ya tiene las dos cosas, así que un `instanceof` o
         * un `?->` acá sería código que no se puede ejecutar nunca —PHPStan lo rechaza por
         * eso, igual que en `ErroresDeLaApiDeIntegracion`—. Si algún día esto se usara en una
         * ruta sin autenticar, el que lo mueva tiene que volver a mirar este bloque.
         */
        $cuenta = $peticion->user();
        $lista = $cuenta->ips_api_permitidas ?? [];

        if ($lista === []) {
            return $next($peticion);
        }

        $ip = IpDeQuienLlama::de($peticion);

        if (IpsPermitidas::permite($lista, $ip)) {
            return $next($peticion);
        }

        $token = $cuenta->currentAccessToken();

        Log::warning('Credencial de API usada desde una IP que no está en la lista', [
            'ruta' => $peticion->path(),
            'metodo' => $peticion->method(),
            'cuenta_id' => $cuenta->getAuthIdentifier(),
            'token_id' => $token->getKey(),
            'token_nombre' => $token->name,
            'ip' => $ip,
            // ⚠️ Toda la cadena, no sólo la IP: es la única forma de medir
            // `api.proxies_despues_de_cloudflare`, y sin ese número el control no deja pasar
            // a nadie. Ver `config/api.php`, que explica cómo se lee esta línea.
            ...IpDeQuienLlama::comoLlego($peticion),
        ]);

        /*
        | ⚠️ **Se le dice al tercero cuál es SU IP, y no la lista.** Su propia IP no es un
        | secreto para él y es lo único que convierte el 403 en algo accionable: «ésa no es la
        | que nos diste». La lista sí se calla: es de la cadetería, y decirle a cualquiera que
        | tenga el token desde dónde sí entraría es regalarle la mitad del trabajo.
        */
        abort(403, $ip !== null
            ? 'Esta credencial sólo se acepta desde las IP autorizadas, y '.$ip.' no es una de ellas.'
            : 'Esta credencial sólo se acepta desde las IP autorizadas, y no se pudo determinar '
              .'desde qué IP llega esta petición.');
    }
}
