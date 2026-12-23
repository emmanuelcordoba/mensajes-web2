<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\VersionDeLaApp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * El piso de versión de una app: la palanca para sacar de la calle una versión rota.
 *
 * Se usa como `version:cadete`, y el piso de cada app vive en `config/api.php`. La cabecera
 * `X-App-Version` ya llega en cada pedido desde la 2.3.14 y la limpia `VersionDeLaApp`; lo
 * único que falta acá es decidir con ella.
 *
 * ⚠️ **Viene apagado, y así se queda.** Sin piso configurado esto no mira nada y devuelve el
 * pedido tal cual. No es para apurar un release normal: para eso están las actualizaciones
 * de Play, que la app ya fuerza al arrancar. Es para el día que una versión salga rota de
 * verdad y haya que sacarla antes de que Play la ofrezca.
 *
 * ⚠️ **Deja al cadete sin poder trabajar, y eso es el punto.** El que tenga un pedido encima
 * lo va a perder de la pantalla y la central va a dejar de verlo reportar: el pedido hay que
 * reasignarlo desde el panel. Quien suba el piso tiene que saber que ése es el costo. Por eso
 * el número va en configuración y se sube a mano, no en cada release.
 *
 * ### ⚠️ Lo medido: el mensaje SÍ le llega al cadete
 *
 * La tarjeta temía que las versiones publicadas no supieran interpretar el 426 y mostraran su
 * error genérico. Leído el código de la app publicada, no es así, y por eso el mensaje de acá
 * está escrito para que lo lea el cadete y no un desarrollador:
 *
 * - `auth.interceptor.ts` **no reintenta ningún 4xx** y sólo desloguea en 401, así que el 426
 *   llega entero a la pantalla que hizo el pedido.
 * - `estado.page.ts:181` —ponerse activo— y `pedidos.page.ts:75,91` —aceptar y rechazar—
 *   ponen `err.error.error` directo en un alerta. Son justamente las tres acciones con las
 *   que un cadete empieza a trabajar, así que ahí el cartel se lee tal cual.
 * - `getcadete` en cambio sólo hace `console.error`: ahí el 426 es mudo y la pantalla
 *   principal se queda sin refrescar. No se rompe, no dice nada.
 * - Y `showAlerta()` reporta el error a `/api/errors`, que es público y queda **afuera** del
 *   piso, así que cada rechazo deja su rastro con la versión que lo provocó.
 *
 * ⚠️ **El formato del cuerpo es el de `ControladorDeLaApp::error()`** —`error` y `code`— y no
 * el de Laravel, porque es el único que la app sabe leer. Si la respuesta no trae `error`, la
 * app muestra «Hubo un error.» y el cadete se queda sin saber qué pasó.
 *
 * ⚠️ **Y no es un control de seguridad.** La versión la escribe el cliente: un APK modificado
 * manda `99.0` y pasa. Sirve para sacar de la calle a los teléfonos honestos, que son todos
 * menos el que ya se tomó el trabajo de modificar la app.
 *
 * ⚠️ **El login queda afuera a propósito**, igual que la postulación, el reseteo de contraseña
 * y el reporte de errores: si no puede ni entrar, no hay pantalla donde mostrarle el mensaje.
 * Y es en el login donde `DispositivoDelCadete` anota la versión, así que dejarlo abierto es
 * lo que permite seguir viendo desde el panel qué versión corre el teléfono que quedó afuera.
 */
class VerificarVersionDeLaApp
{
    /**
     * 426 Upgrade Required.
     *
     * ⚠️ Es un uso por convención, no el del RFC: ahí el 426 habla de cambiar de protocolo y
     * pide una cabecera `Upgrade`, que acá no significaría nada y por eso no se manda. Se usa
     * igual porque es el código que todo el mundo usa para «actualizá la app» y porque no se
     * confunde con ninguno de los que la API ya devuelve: ni 401 —que desloguea—, ni 403
     * —que es el rol—, ni 429 —que es el tope—.
     */
    public const CODIGO = 426;

    /** Lo que ve el cadete, tal cual, en el alerta de la app. */
    public const MENSAJE = 'Esta versión de la app ya no se puede usar. Actualizala desde Play Store para seguir trabajando.';

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $peticion, Closure $next, string $app): Response
    {
        $piso = config('api.version_minima.'.$app);

        // La palanca baja: ni se mira la cabecera.
        if (! is_string($piso) || $piso === '') {
            return $next($peticion);
        }

        $version = VersionDeLaApp::de($peticion);

        if (VersionDeLaApp::esAlMenos($version, $piso)) {
            return $next($peticion);
        }

        $cuenta = $peticion->user();

        /*
        | ⚠️ Queda escrito cada rechazo, y no es ruido: el día que se suba el piso, esto es lo
        | único que dice a cuántos cadetes dejó afuera y con qué versiones. Sin eso, subirlo es
        | a ciegas y bajarlo también. Mismos campos que el aviso del tope en `bootstrap/app.php`
        | —el id de la cuenta y el móvil, que son los que sirven para buscar en el panel—, sin
        | nombre ni teléfono.
        */
        Log::warning('Pedido rechazado por el piso de versión de la app', [
            'app' => $app,
            'ruta' => $peticion->path(),
            'cuenta_id' => $cuenta?->getAuthIdentifier(),
            'movil' => $cuenta instanceof User ? $cuenta->cadete?->numero_movil : null,
            'version_app' => $version,
            'piso' => $piso,
        ]);

        return response()->json(
            ['error' => self::MENSAJE, 'code' => self::CODIGO],
            self::CODIGO,
        );
    }
}
