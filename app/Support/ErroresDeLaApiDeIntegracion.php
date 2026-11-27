<?php

namespace App\Support;

use App\Services\CredencialDeIntegracion;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\Exceptions\MissingAbilityException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Los errores de la puerta de la API de integración, dichos como los dice el resto de la API.
 *
 * ⚠️ **Sin esto, los dos errores que un tercero recibe primero son los únicos que no hablan
 * el formato de la API.** Todo lo demás —el 422 de validación, los errores del controlador—
 * contesta `{error, code}`; el 401 de `auth:sanctum` y el 403 de los permisos los arma
 * Laravel, así que salían como `{"message":"Unauthenticated."}` y
 * `{"message":"Invalid ability provided."}`: otra forma, en inglés, y con el stack completo
 * y las rutas absolutas del servidor encima cuando `APP_DEBUG` está prendido. Quien integre
 * va a parsear por `code`, y justo en el error de credencial no lo iba a encontrar.
 *
 * ⚠️ **Se aplica sólo a `api/clientesapi/*`, y es a propósito.** Las dos apps publicadas
 * reciben hoy el `{"message":"Unauthenticated."}` de Laravel en sus 401, y hay teléfonos
 * con versiones viejas allá afuera: cambiarles la forma del error desde el servidor es
 * romper algo que funciona para arreglar algo que nadie usa todavía. Cuando se toque el
 * contrato de las apps, esto se extiende; por ahora `sobre()` devuelve null fuera de este
 * prefijo y el resto de la API queda exactamente como estaba.
 *
 * ⚠️ **`MissingAbilityException` no se puede escuchar directo**, y es la trampa de todo
 * esto: `Handler::render()` llama a `prepareException()` ANTES de consultar estos
 * renderizadores, y ahí la excepción de Sanctum —que es una `AuthorizationException`— ya
 * quedó convertida en `AccessDeniedHttpException`. Un `render(fn (MissingAbilityException
 * $e) => ...)` se escribe bien, no tira ningún error y nunca se ejecuta. Lo que sí queda es
 * la original como `getPrevious()`, que es de donde se saca qué permiso faltó.
 */
final class ErroresDeLaApiDeIntegracion
{
    /** Las rutas que esto contesta, y nada más que ésas. */
    public const RUTAS = 'api/clientesapi/*';

    public static function registrar(Exceptions $exceptions): void
    {
        /*
         * No hay token, o el que vino no existe.
         *
         * ⚠️ `AuthenticationException` sí llega entera: `prepareException()` no la toca y la
         * resuelve el `match` del final de `Handler::render()`, después de estos
         * renderizadores.
         */
        $exceptions->render(fn (AuthenticationException $e, Request $peticion) => self::sobre(
            $peticion,
            401,
            'Falta la credencial o no es válida. Va en la cabecera «Authorization: Bearer ...».',
        ));

        /*
         * El token existe pero no alcanza: le falta el permiso, o la cuenta no es de
         * integración.
         *
         * ⚠️ Se escucha la interfaz y no una clase porque los dos 403 de este prefijo llegan
         * como excepciones distintas: `AccessDeniedHttpException` cuando falta un permiso y
         * un `HttpException` pelado cuando `VerificarRol` llama a `abort(403)`. Los códigos
         * que no son de la puerta se devuelven con null, así que el 429 del tope sigue
         * cayendo en su propio renderizador y el 404 en el de Laravel.
         */
        $exceptions->render(function (HttpExceptionInterface $e, Request $peticion): ?JsonResponse {
            if (! in_array($e->getStatusCode(), [401, 403], true)) {
                return null;
            }

            return self::sobre($peticion, $e->getStatusCode(), self::porQueNoPasa($e));
        });
    }

    /**
     * El formato de error de esta API, o null si la petición no es suya.
     *
     * Es el mismo `{error, code}` de `PedidoController::error()` y del 422 de
     * `PeticionDeLaApi`. Tres lugares lo arman porque los tres errores nacen en capas
     * distintas; lo que no puede haber es tres formas.
     */
    protected static function sobre(Request $peticion, int $codigo, string $mensaje): ?JsonResponse
    {
        if (! $peticion->is(self::RUTAS)) {
            return null;
        }

        return response()->json(['error' => $mensaje, 'code' => $codigo], $codigo);
    }

    /**
     * Por qué no pasa, dicho de manera que el que integra sepa qué hacer.
     *
     * ⚠️ **Cuando falta un permiso se nombra cuál**, con el texto que se ve en el panel al
     * emitir la credencial. Es lo que convierte un 403 en algo accionable: el que integra no
     * eligió los permisos —los eligió la cadetería al emitir— así que sin el nombre no tiene
     * manera de saber qué pedir. Y no se filtra nada: el que manda el token es el dueño del
     * token.
     */
    protected static function porQueNoPasa(HttpExceptionInterface $e): string
    {
        // ⚠️ `HttpExceptionInterface` no extiende `Throwable`, pero todo lo que la implementa
        // lo es: PHPStan rechaza la comprobación por redundante.
        $original = $e->getPrevious();

        if ($original instanceof MissingAbilityException) {
            $faltan = [];

            foreach ($original->abilities() as $permiso) {
                $permiso = (string) $permiso;

                $faltan[] = array_key_exists($permiso, CredencialDeIntegracion::PERMISOS)
                    ? '«'.CredencialDeIntegracion::PERMISOS[$permiso].'» ('.$permiso.')'
                    : $permiso;
            }

            return 'Esta credencial no tiene permiso para esto. Le falta '.implode(', ', $faltan).'.';
        }

        // El de `VerificarRol`, que ya viene escrito y en castellano.
        return $e->getMessage() !== '' ? $e->getMessage() : 'No tenés autorización para entrar acá.';
    }
}
