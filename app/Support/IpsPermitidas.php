<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * La lista de IP desde las que se acepta la credencial de una cuenta de integración.
 *
 * ⚠️ **Vacía significa «desde cualquier lado»**, que es el comportamiento de siempre y el que
 * queda por omisión. Cargarla es optar por el control, nunca lo contrario: el día que se
 * agregó esto ninguna cuenta tenía lista, así que nada cambió para nadie.
 *
 * ⚠️ **Es el control que más compra por lo que cuesta.** La credencial es un token estático
 * de vida larga —ver `CredencialDeIntegracion`, donde está escrito por qué— y la contrapartida
 * de eso es que, filtrado, vale hasta que alguien lo note. Un sistema de terceros sale casi
 * siempre desde IP fijas: con la lista cargada, el token filtrado no sirve desde otro lugar.
 * Es el mismo razonamiento que ya está escrito en `GoogleMaps` sobre restringir la clave del
 * servidor por IP en lugar de por *referrer*.
 *
 * ⚠️ **Dónde se lee la IP es la mitad difícil de esto, y no está acá**: está en
 * `IpDeQuienLlama`, con la medición de por qué `$request->ip()` no sirve detrás de Cloudflare.
 * Esta clase sólo compara.
 *
 * ⚠️ **Acepta rangos CIDR y no sólo IP sueltas**, porque un tercero detrás de un par de
 * salidas NAT da un `/29` y no cinco líneas. La comparación la hace `IpUtils` de Symfony, que
 * es la que usa el propio framework para los proxies de confianza: entiende v4 y v6, y
 * resuelve el rango. Escribirla a mano con `ip2long` se rompe en IPv6 en silencio.
 */
final class IpsPermitidas
{
    /**
     * Cuántas entradas entran.
     *
     * No es una limitación técnica: es que una lista de IP que no se puede leer de un vistazo
     * no se revisa nunca, y una cuenta de integración que necesita treinta salidas distintas
     * no tiene IP fijas y entonces esto no es el control que le corresponde.
     */
    public const MAXIMO = 20;

    /** Lo que entra en una línea: `181.10.20.30` o `181.10.20.0/24`. */
    public const LARGO_DE_UNA = 49;

    /**
     * Si esta IP pasa.
     *
     * ⚠️ **Una lista vacía deja pasar y una IP desconocida no.** Son los dos casos límite y
     * van para lados distintos a propósito: sin lista no hay control que aplicar, pero con
     * lista cargada «no sé desde dónde llega» es un no. Ver `IpDeQuienLlama::de()`, que
     * devuelve null justamente para eso.
     *
     * @param  list<string>  $lista
     */
    public static function permite(array $lista, ?string $ip): bool
    {
        if ($lista === []) {
            return true;
        }

        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return IpUtils::checkIp($ip, $lista);
    }

    /**
     * Si esta línea es una IP o un rango que se pueda comparar.
     *
     * ⚠️ **No hay regla `ip` que acepte CIDR**, así que esto no se puede delegar a la
     * validación de Laravel: `ip` rechaza `181.10.20.0/24`. Y aceptar algo que `IpUtils` no
     * entienda es cargar una línea que no va a coincidir nunca, o sea una lista que parece
     * cargada y no autoriza a nadie.
     */
    public static function esValida(string $entrada): bool
    {
        $entrada = trim($entrada);

        if ($entrada === '' || mb_strlen($entrada) > self::LARGO_DE_UNA) {
            return false;
        }

        if (! str_contains($entrada, '/')) {
            return filter_var($entrada, FILTER_VALIDATE_IP) !== false;
        }

        [$direccion, $prefijo] = explode('/', $entrada, 2);

        if (filter_var($direccion, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // El prefijo es un entero sin signo y sin ceros adelante, y no pasa del largo de la
        // familia: 32 en v4 y 128 en v6.
        if (preg_match('/^(0|[1-9][0-9]*)$/', $prefijo) !== 1) {
            return false;
        }

        $maximo = filter_var($direccion, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? 32 : 128;

        return (int) $prefijo <= $maximo;
    }

    /**
     * Del cuadro de texto del panel a la lista que se guarda, o null si no quedó nada.
     *
     * ⚠️ **Null y no `[]`.** Una sola forma de decir «sin lista»: la columna tiene un CHECK
     * que exige un arreglo con al menos un elemento, así que un `[]` guardado sería una
     * segunda forma de decir lo mismo y el día que alguien pregunte `=== []` en un lado y
     * `=== null` en el otro, una de las dos comprobaciones se equivoca.
     *
     * ⚠️ **Se quitan las repetidas pero no se reordena.** El orden es el que escribió la
     * persona, y una lista que se reacomoda sola al guardar hace dudar de si se guardó lo
     * que se puso.
     *
     * @return list<string>|null
     */
    public static function normalizar(?string $texto): ?array
    {
        $lineas = preg_split('/[\r\n,]+/', (string) $texto) ?: [];
        $lineas = array_map(trim(...), $lineas);
        $lineas = array_values(array_unique(array_filter($lineas, fn (string $linea): bool => $linea !== '')));

        return $lineas === [] ? null : $lineas;
    }

    /**
     * De la lista guardada al cuadro de texto, una por línea.
     *
     * @param  list<string>|null  $lista
     */
    public static function comoTexto(?array $lista): ?string
    {
        return $lista === null || $lista === [] ? null : implode("\n", $lista);
    }
}
