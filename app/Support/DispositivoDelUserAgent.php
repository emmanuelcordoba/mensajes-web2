<?php

namespace App\Support;

/**
 * Qué teléfono es, leído del User-Agent.
 *
 * ⚠️ **Existe porque el dato ya estaba llegando y se tiraba.** Medido contra producción el
 * 2026-12-17, un `POST /api/actualizarubicacion` real de la app del cadete llega así:
 *
 * ```
 * Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP2A.260605.016)
 * ```
 *
 * Trae la versión de Android y el modelo. O sea que el parque entero de teléfonos pasa por
 * el servidor en cada ubicación —el pedido más frecuente que hay— sin que nadie lo anote.
 *
 * ⚠️ **Entiende las DOS formas, y eso no es por las dudas.** Ésa es la del cliente HTTP de
 * Java, y llega porque la app tiene `CapacitorHttp.enabled: true`, que se puso a propósito
 * como parte del arreglo de la ubicación en segundo plano. El día que alguien toque esa
 * opción, los mismos pedidos pasan a salir del WebView y el UA cambia de forma:
 *
 * ```
 * Mozilla/5.0 (Linux; Android 14; SM-A556B) AppleWebKit/537.36 (KHTML, like Gecko) …
 * ```
 *
 * Un parser que sólo entendiera `Dalvik/…` se quedaría mudo justo ahí, y en silencio: las
 * columnas empezarían a llenarse de null sin que nada falle. Por eso además se guarda la
 * cadena cruda, en `cadetes.dispositivo_user_agent`.
 *
 * ⚠️ **Es dato de afuera: se limita y se limpia**, igual que `VersionDeLaApp`. Lo escribe
 * el teléfono, y cualquiera con `curl` puede poner lo que quiera. Va a parar a una columna
 * que después se lee en el panel.
 */
class DispositivoDelUserAgent
{
    /** Lo que entra en `cadetes.dispositivo_user_agent`. */
    public const LARGO_DEL_CRUDO = 500;

    private const LARGO_DEL_MODELO = 100;

    private const LARGO_DEL_SISTEMA = 60;

    public function __construct(
        public readonly ?string $modelo,
        public readonly ?string $sistema,
        public readonly ?string $crudo,
    ) {}

    /** Nada: ni UA, o uno que no se parece a nada conocido. */
    public static function desconocido(?string $crudo = null): self
    {
        return new self(null, null, self::recortar($crudo, self::LARGO_DEL_CRUDO));
    }

    public static function de(?string $userAgent): self
    {
        $crudo = is_string($userAgent) ? trim($userAgent) : '';

        if ($crudo === '') {
            return self::desconocido();
        }

        return self::android($crudo)
            ?? self::ios($crudo)
            ?? self::desconocido($crudo);
    }

    /** Si el parser sacó algo en limpio. */
    public function conocido(): bool
    {
        return $this->modelo !== null || $this->sistema !== null;
    }

    /**
     * Qué aparato es, para comparar contra el guardado.
     *
     * Dos pedidos del mismo teléfono tienen que dar la misma huella aunque la versión de la
     * app haya cambiado en el medio: por eso NO entra la versión, ni la cadena cruda, que
     * cambia sola cuando Android recibe un parche (`Build/CP2A.260605.016`).
     */
    public function huella(): string
    {
        return ($this->modelo ?? '?').'|'.($this->sistema ?? '?');
    }

    /**
     * `Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP2A.260605.016)`
     * `Mozilla/5.0 (Linux; Android 14; SM-A556B) AppleWebKit/537.36 …`
     *
     * ⚠️ El modelo es lo que va DESPUÉS de la versión de Android y antes del `Build/` o del
     * paréntesis que cierra. En la forma de Dalvik viene con el número de build pegado
     * atrás y en la del WebView no, así que el `Build/…` se corta aparte.
     */
    private static function android(string $crudo): ?self
    {
        if (preg_match('/Android\s+([0-9][0-9._]*)/i', $crudo, $version) !== 1) {
            return null;
        }

        $sistema = 'Android '.rtrim($version[1], '._');

        $modelo = null;

        if (preg_match('/Android\s+[0-9][0-9._]*;\s*([^;)]+)/i', $crudo, $coincidencia) === 1) {
            // `SM-A556E Build/CP2A.260605.016` → `SM-A556E`
            $modelo = trim(preg_replace('/\s*Build\/.*$/i', '', trim($coincidencia[1])) ?? '');
        }

        return new self(
            self::recortar($modelo === '' ? null : $modelo, self::LARGO_DEL_MODELO),
            self::recortar($sistema, self::LARGO_DEL_SISTEMA),
            self::recortar($crudo, self::LARGO_DEL_CRUDO),
        );
    }

    /**
     * `Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) …`
     *
     * Todavía no hay un solo iPhone —las dos apps se publican sólo en Play— pero el día que
     * lo haya, esto es la diferencia entre verlo en el panel y que aparezca en blanco. El
     * guion bajo de `17_0` es como iOS escribe el punto.
     */
    private static function ios(string $crudo): ?self
    {
        if (preg_match('/\b(iPhone|iPad|iPod)\b/i', $crudo, $aparato) !== 1) {
            return null;
        }

        $sistema = null;

        if (preg_match('/OS\s+([0-9]+(?:[._][0-9]+)*)\s+like Mac OS X/i', $crudo, $version) === 1) {
            $sistema = 'iOS '.str_replace('_', '.', $version[1]);
        }

        return new self(
            self::recortar(ucfirst(mb_strtolower($aparato[1])) === 'Ipad' ? 'iPad' : $aparato[1], self::LARGO_DEL_MODELO),
            self::recortar($sistema, self::LARGO_DEL_SISTEMA),
            self::recortar($crudo, self::LARGO_DEL_CRUDO),
        );
    }

    /**
     * ⚠️ Se limpia lo que se va a guardar, no sólo se recorta. Un UA con saltos de línea
     * adentro parte en dos cualquier renglón de log que lo imprima, y es el mismo agujero
     * que ya tuvo `VersionDeLaApp`.
     */
    private static function recortar(?string $valor, int $largo): ?string
    {
        if ($valor === null) {
            return null;
        }

        $limpio = trim(preg_replace('/[[:cntrl:]]+/u', ' ', $valor) ?? '');

        return $limpio === '' ? null : mb_substr($limpio, 0, $largo);
    }
}
