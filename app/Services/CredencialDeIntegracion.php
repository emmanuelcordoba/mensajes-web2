<?php

namespace App\Services;

use App\Models\PersonalAccessToken;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Sanctum\NewAccessToken;

/**
 * La credencial con la que un tercero entra a la API de integración: emitirla, acotarla y
 * rotarla.
 *
 * ⚠️ **Sin esto la API no se puede usar.** Está portada y probada desde `e5abb59`, pero el
 * panel nuevo no tenía cómo emitirle un token a una cuenta `cliente_api`, así que literalmente
 * nadie podía llamarla. Es lo que `UserResource` dejaba anotado como pendiente.
 *
 * ## Por qué un token estático y no OAuth
 *
 * Se evaluaron tres esquemas el 2026-11-27:
 *
 * - **Contraseña de la cuenta → token.** Descartado. Para re-loguearse, el sistema del tercero
 *   tiene que guardar la contraseña de forma recuperable, así que no elimina el secreto: lo
 *   empeora. Y acá la contraseña vale más que la API: una cuenta `cliente_api` es una cuenta
 *   de panel y tiene recuperación por mail —ver `RecuperacionDeContrasena`—, así que filtrada
 *   la configuración del tercero se compromete la cuenta y no sólo la integración. Tiene
 *   nombre, *Resource Owner Password Credentials*, y está desaconsejado en OAuth 2.1.
 * - **`client_id` + `client_secret` → token corto.** Es el estándar para máquina a máquina y
 *   acá no paga: el beneficio es que el token de acceso vence, pero el secreto de vida larga
 *   sigue existiendo y sigue viviendo en la configuración del tercero, que es lo que de verdad
 *   se filtra. El esquema rinde cuando el token cruza más fronteras que el secreto —varios
 *   servicios, un gateway, logs de cabeceras—; acá es un servidor llamando a tres endpoints.
 * - **Token estático de Sanctum, acotado por permisos.** Es esto.
 *
 * ⚠️ **Cuándo revisar la decisión**: si se dan de alta varios terceros sin intervención
 * manual, emitir a mano se vuelve el cuello de botella y ahí sí `client_credentials` — con
 * Passport y no a mano, porque un endpoint de token hecho en casa se equivoca en silencio en
 * la comparación del secreto, en el vencimiento y en la revocación.
 *
 * ## Lo que hace aceptable un token de vida larga
 *
 * ⚠️ **Nunca se emite con `*`.** `createToken()` sin permisos deja `['*']`, que pasa cualquier
 * comprobación de ability presente y futura: un token emitido hoy alcanzaría endpoints que
 * todavía no existen. Acá los permisos son obligatorios y explícitos, y `PERMISOS` es la lista
 * cerrada.
 *
 * ⚠️ **El texto plano se devuelve una vez y no queda guardado** (SEC-5: en el sistema viejo
 * vivía en `users.api_token` en texto plano y el panel lo mostraba cuando se lo pidieran). Por
 * eso el camino de recuperación y el de rotación son el mismo: si el tercero lo pierde, se le
 * emite otro.
 *
 * ⚠️ **Y por eso los tokens tienen nombre.** Uno por integración y por ambiente, así se le
 * puede dar uno de prueba y uno productivo y revocar uno sin tocar el otro. Emitir con un
 * nombre que ya existe revoca el anterior de ESE nombre y deja los demás en pie, que es
 * exactamente lo que se espera de «rotá el de producción».
 */
class CredencialDeIntegracion
{
    /** Cotizar un viaje, que no escribe nada. */
    public const COTIZAR = 'pedidos:cotizar';

    /** Dar de alta un pedido. */
    public const CREAR = 'pedidos:crear';

    /**
     * Leer un pedido ya creado.
     *
     * ⚠️ **Todavía no hay endpoint que lo pida**: la lectura es API 4/7. Se ofrece igual, y a
     * propósito: si no estuviera, los tokens emitidos ahora no podrían leer cuando la ruta
     * aparezca y habría que reemitirlos uno por uno el día del despliegue.
     */
    public const LEER = 'pedidos:leer';

    /**
     * Los permisos que se pueden conceder, con lo que significan.
     *
     * Es la lista cerrada: el panel ofrece esto y el servicio no acepta nada afuera.
     *
     * @var array<string, string>
     */
    public const PERMISOS = [
        self::COTIZAR => 'Cotizar un viaje (no crea nada)',
        self::CREAR => 'Dar de alta un pedido',
        self::LEER => 'Consultar el estado de sus pedidos',
    ];

    /** Con qué nombre se emite cuando nadie elige uno. */
    public const NOMBRE_POR_OMISION = 'Producción';

    /** Cuánto texto entra en el nombre, que es lo que la columna guarda. */
    public const LARGO_DEL_NOMBRE = 255;

    /**
     * Por qué esta cuenta no puede tener credencial de integración, o null si puede.
     *
     * ⚠️ **La pregunta se hace en los dos lados**: la pantalla antes de dibujar el botón y el
     * servicio antes de escribir. Es la forma que ya tiene `BajaDeCliente::porQueNo()`, y el
     * motivo es el mismo: el que se desincroniza en silencio es el listado, que ofrece algo
     * que después falla.
     */
    public static function porQueNo(User $cuenta): ?string
    {
        if (! $cuenta->tieneRol(Rol::CLIENTE_API)) {
            return 'Sólo las cuentas de integración tienen credencial de API. Esta cuenta es '
                .($cuenta->rol->display_rol ?? 'sin rol').'.';
        }

        if ($cuenta->trashed()) {
            return 'La cuenta está dada de baja. Restaurala antes de emitirle una credencial.';
        }

        if ($cuenta->estaBloqueado()) {
            return 'La cuenta está bloqueada, así que su token no entraría a ningún lado.';
        }

        return null;
    }

    /**
     * Emite una credencial y devuelve su texto plano, que es la única vez que se puede leer.
     *
     * ⚠️ **Revoca antes de emitir, y en ese orden a propósito** —como el `regenerarToken()` del
     * sistema viejo—: si la emisión falla, la cuenta queda sin token, que es recuperable, y no
     * con dos válidos a la vez. Revocar después dejaría una ventana en la que los dos sirven.
     *
     * @param  list<string>  $permisos  Al menos uno, de `PERMISOS`.
     *
     * @throws \InvalidArgumentException Si la cuenta no puede tener credencial, o los permisos
     *                                   están vacíos o no son de la lista.
     */
    public function emitir(User $cuenta, ?string $nombre = null, array $permisos = []): NewAccessToken
    {
        $motivo = self::porQueNo($cuenta);

        if ($motivo !== null) {
            throw new \InvalidArgumentException($motivo);
        }

        $nombre = trim($nombre ?? '') !== '' ? trim((string) $nombre) : self::NOMBRE_POR_OMISION;
        $permisos = self::permisosValidos($permisos);

        $this->revocarPorNombre($cuenta, $nombre);

        return $cuenta->createToken($nombre, $permisos);
    }

    /**
     * Las credenciales que tiene hoy, la más nueva primero.
     *
     * Devuelve los tokens y no un arreglo armado: de un token sólo queda el hash, así que
     * lo útil es lo que el modelo ya sabe —nombre, permisos, último uso, vencimiento— y
     * copiarlo a mano era repetir la fila con otros nombres.
     *
     * @return Collection<int, PersonalAccessToken>
     */
    public static function suyas(User $cuenta): Collection
    {
        /** @var Collection<int, PersonalAccessToken> $tokens */
        $tokens = $cuenta->tokens()->orderByDesc('created_at')->get();

        return $tokens;
    }

    /** Revoca una credencial concreta. Devuelve si había algo que revocar. */
    public function revocar(User $cuenta, int|string $id): bool
    {
        return $cuenta->tokens()->whereKey($id)->delete() > 0;
    }

    /** Revoca las que tengan este nombre. Devuelve cuántas. */
    public function revocarPorNombre(User $cuenta, string $nombre): int
    {
        return $cuenta->tokens()->where('name', $nombre)->delete();
    }

    /**
     * Los permisos de un token, en castellano y en el orden de `PERMISOS`.
     *
     * ⚠️ **Un `*` se dice como lo que es.** No lo emite este servicio, pero las dos apps crean
     * sus tokens así, y si alguna vez aparece uno en una cuenta de integración la pantalla
     * tiene que mostrarlo y no esconderlo detrás de una lista vacía.
     *
     * @return list<string>
     */
    public static function comoTexto(PersonalAccessToken $token): array
    {
        /** @var list<string> $permisos */
        $permisos = $token->abilities ?? [];

        if (in_array('*', $permisos, true)) {
            return ['Todos los permisos (*)'];
        }

        $texto = [];

        foreach (array_keys(self::PERMISOS) as $permiso) {
            if (in_array($permiso, $permisos, true)) {
                $texto[] = self::PERMISOS[$permiso];
            }
        }

        return $texto;
    }

    /**
     * @param  list<string>  $permisos
     * @return list<string>
     *
     * @throws \InvalidArgumentException
     */
    protected static function permisosValidos(array $permisos): array
    {
        $validos = array_values(array_intersect(array_keys(self::PERMISOS), $permisos));

        if ($validos === []) {
            throw new \InvalidArgumentException(
                'Una credencial necesita al menos un permiso: sin ninguno no sirve para nada, '
                .'y emitirla sin lista le daría todos.'
            );
        }

        return $validos;
    }
}
