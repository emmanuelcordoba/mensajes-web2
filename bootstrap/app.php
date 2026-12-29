<?php

use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\VerificarIpDeLaApi;
use App\Http\Middleware\VerificarRol;
use App\Http\Middleware\VerificarVersionDeLaApp;
use App\Models\User;
use App\Support\ErroresDeLaApiDeIntegracion;
use App\Support\VersionDeLaApp;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        /*
        | A dónde va alguien que ya entró y vuelve a pedir /login o /register.
        |
        | ⚠️ Es un segundo lugar que decide lo mismo que config/fortify.php, y por eso
        | lee de ahí en vez de repetir la ruta: Fortify manda a su `home` después de
        | entrar, pero a quien YA está adentro lo redirige RedirectIfAuthenticated, que
        | es de Laravel y no mira esa configuración. Sin esta línea, el que ya entró
        | caía en /dashboard aunque el login mandara al panel.
        */
        $middleware->redirectUsersTo(fn () => config('fortify.home'));

        $middleware->web(append: [
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        /*
        | Cuántos pedidos por minuto aguanta la API.
        |
        | ⚠️ **Son los 120 del sistema viejo** —`throttle.user:120,1` en su Kernel—, y acá
        | faltaban: el grupo `api` del esqueleto de Laravel no trae ninguno, así que las tres
        | rutas públicas estaban sin tope. Una de ellas, la postulación, acepta cuatro
        | imágenes de hasta 4 MB cada una sin pedir token.
        |
        | ⚠️ El sistema viejo necesitaba una subclase propia —`ThrottleRequestsByUser`— porque
        | Passport no resolvía el usuario antes de que corriera `auth:api`. El `throttle` del
        | framework ya hace lo mismo: cuenta por id cuando hay cuenta y por IP cuando no.
        |
        | ⚠️ **Dejó de ser `throttle:120,1` para ser un limitador con nombre**, y no es
        | cosmético: la ubicación necesita su propio balde, más chico, para que un teléfono
        | con el GPS enloquecido no se coma el presupuesto con el que ese mismo cadete tiene
        | que ver y aceptar pedidos. Los números y el por qué están en
        | `AppServiceProvider::configureRateLimiting()`.
        */
        $middleware->api(prepend: ['throttle:api']);

        /*
        | Los dos filtros de la API, que miran cosas distintas.
        |
        | `rol` es de la CUENTA: se usa como `rol:admin` o `rol:empleado,admin`, igual que
        | en el panel viejo.
        |
        | `permisos` es del TOKEN, y viene de Sanctum. Es lo que deja que una credencial de
        | integración pueda cotizar y no dar de alta: el rol no alcanza, porque es todo o
        | nada para todas las rutas de ese consumidor. Ver `CredencialDeIntegracion`.
        |
        | ⚠️ Se usa `CheckAbilities` —el de Sanctum que exige TODOS los permisos que se le
        | pasan— y no `CheckForAnyAbility`. Con un permiso por ruta dan lo mismo, y el día
        | que una ruta pida dos, exigir los dos es lo que uno espera al leerlo.
        |
        | ⚠️ **El nombre de un permiso lleva dos puntos** —`pedidos:crear`— y los dos
        | puntos son también lo que separa un middleware de sus parámetros. No choca:
        | Laravel parte en el PRIMERO nada más, así que `permisos:pedidos:crear` llega como
        | el parámetro `pedidos:crear`. Hay una prueba que lo fija, porque es la clase de
        | cosa que al leerla parece un error.
        */
        /*
        | Y el tercero, que mira de DÓNDE llega.
        |
        | `ip` no toma parámetros porque la lista no vive en la ruta: es de la cuenta, y una
        | cuenta sin lista pasa igual que antes. Va después de `auth:sanctum` en el grupo,
        | que es lo que lo hace tener algo que mirar. Ver `VerificarIpDeLaApi`.
        */
        /*
        | Y el cuarto, que mira QUÉ VERSIÓN de la app está hablando.
        |
        | `version:cadete` lee el piso de `config/api.php` y contesta 426 por debajo de él. Es
        | una palanca de emergencia y **viene apagada**: sin piso configurado no mira nada. Ver
        | `VerificarVersionDeLaApp`, que explica por qué el login queda afuera y por qué el
        | mensaje está escrito para que lo lea el cadete.
        */
        $middleware->alias([
            'rol' => VerificarRol::class,
            'permisos' => CheckAbilities::class,
            'ip' => VerificarIpDeLaApi::class,
            'version' => VerificarVersionDeLaApp::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        /*
        | Los 401 y 403 de la API de integración, en el formato de la API.
        |
        | ⚠️ El orden con el renderizador del tope de pedidos que está más abajo no choca:
        | ése escucha una `ThrottleRequestsException` y devuelve null para no cambiar la
        | respuesta, y éste devuelve null para todo lo que no sea 401 ni 403 de este
        | prefijo. El por qué —y por qué sólo para este prefijo— está en la clase.
        */
        ErroresDeLaApiDeIntegracion::registrar($exceptions);

        /*
        | Cada vez que alguien se pasa del tope, queda escrito quién.
        |
        | ⚠️ **Es lo único que contesta la pregunta de quién.** El monitoreo de Laravel
        | Cloud dice cuántos 429 hubo y en qué ruta —187 en un día sobre
        | `/api/actualizarubicacion`—, pero no de quién, y con el tope contando por cuenta
        | (ver `tests/Feature/Api/TopeDePedidosTest.php`) un 429 significa que ESE cadete
        | hizo 120 pedidos en un minuto. Sin el móvil no hay manera de saber cuál, ni si
        | son muchos cadetes o siempre el mismo teléfono con el GPS enloquecido.
        |
        | ⚠️ Devuelve null a propósito: esto escucha, no responde. El 429 que recibe la app
        | lo sigue armando Laravel, con sus cabeceras `Retry-After` y todo. Un `return`
        | distinto de null acá le cambiaría la respuesta a la app sin querer.
        |
        | ⚠️ Nada de datos personales: el id de la cuenta y el número de móvil, que son los
        | que sirven para buscar en el panel. Ni nombre, ni teléfono, ni el cuerpo.
        |
        | ⚠️ **Y la versión de la app, que es la pregunta que no se podía contestar.** Con
        | el móvil 1716 se supo quién y cuánto, pero no QUÉ versión corría ese teléfono, y
        | sin eso no se puede distinguir un error que ya está arreglado de uno que no. Las
        | 23 cabeceras que llegaban no traían ninguna; desde la 2.3.14 la app manda
        | `X-App-Version` en cada pedido. Null significa una versión vieja, que ya es una
        | respuesta.
        */
        $exceptions->render(function (ThrottleRequestsException $e, Request $peticion) {
            $cuenta = $peticion->user();

            Log::warning('Tope de pedidos superado', [
                'ruta' => $peticion->path(),
                'metodo' => $peticion->method(),
                'cuenta_id' => $cuenta?->getAuthIdentifier(),
                'movil' => $cuenta instanceof User ? $cuenta->cadete?->numero_movil : null,
                // Sin cuenta el tope cuenta por IP, así que ahí la IP es la única pista.
                'ip' => $peticion->ip(),
                'version_app' => VersionDeLaApp::de($peticion),
                'reintentar_en' => $e->getHeaders()['Retry-After'] ?? null,
            ]);

            return null;
        });
    })->create();
