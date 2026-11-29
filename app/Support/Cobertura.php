<?php

namespace App\Support;

/**
 * El área de cobertura: dónde trabaja la cadetería.
 *
 * ⚠️ **Existe para que haya UN lector de `config/cobertura.php`.** Hasta ahora esa
 * configuración la leía `Ubicacion` en tres lugares con `config()` suelto, y la app de
 * clientes tenía su propia copia escrita a mano: `LOCALIDADES_CUBIERTAS` en
 * `alta.page.ts:39`, la provincia comparada contra el literal `'Tucumán'` en la línea 324, y
 * el rectángulo del buscador en `modal-direccion.page.ts:22-23`. O sea que agregar una
 * localidad al área obligaba a **publicar una versión nueva de la app en Play y esperar que
 * todos actualicen**, y mientras tanto el servidor aceptaba una dirección que la app
 * rechazaba, o al revés.
 *
 * Esta clase es lo que esa lista deja de ser: un dato del servidor que la app pide.
 *
 * ⚠️ **Sigue viviendo en un archivo de configuración y no en la base**, así que cambiar el
 * área pide un despliegue. Se podría mover a `configuraciones`, la tabla que la oficina edita
 * desde el panel, y entonces no pediría ni eso. No se hizo acá y conviene saber por qué: esa
 * tabla guarda **escalares** —`valor` es TEXT y `tipo` es `numero` o `texto`—, y esto es una
 * lista de cinco localidades más dos esquinas de un rectángulo. Entrarían como JSON dentro de
 * un `texto`, que es meter una estructura en una columna que no la sabe validar, y además
 * haría falta una pantalla en el panel para editarla sin romperla. Es su propia tarea.
 *
 * ⚠️ **Las coordenadas se llaman `lat` y `lon`**, como en todo el resto de esta API y del
 * esquema (`cadetes.ubicacion_lon`, `direcciones_clientes.lon`, `paradas_pedidos.lon`). En el
 * SDK de Google son `lat`/`lng`, así que la app tiene que renombrar una de las dos al armar un
 * `LatLngBounds` — ya lo hace para las direcciones guardadas, y tener `lon` en un endpoint y
 * `lng` en otro sería peor que renombrar.
 */
class Cobertura
{
    /** La provincia, que tiene que coincidir exacta. */
    public static function provincia(): string
    {
        $provincia = config('cobertura.provincia');

        return is_string($provincia) ? $provincia : '';
    }

    /**
     * Las localidades cubiertas.
     *
     * @return list<string>
     */
    public static function localidades(): array
    {
        $localidades = config('cobertura.localidades');

        if (! is_array($localidades)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $l): string => (string) $l, $localidades));
    }

    /**
     * Dónde centrar el mapa cuando todavía no hay una dirección elegida.
     *
     * Hoy está escrito en `alta.page.ts:37` como `CENTRO_DEL_MAPA`. No es cobertura en sentido
     * estricto —no decide si una dirección entra— pero es el mismo dato con el mismo problema:
     * mover el centro del mapa no debería pedir publicar la app.
     *
     * @return array{lat: float, lon: float}
     */
    public static function centro(): array
    {
        return self::punto('cobertura.centro');
    }

    /**
     * El rectángulo que sesga el buscador de direcciones hacia Tucumán.
     *
     * Es el `locationBias` de `modal-direccion.page.ts:121`. **Sesga, no limita**: Google
     * sigue pudiendo devolver un lugar de afuera, y quien decide si entra es
     * `Ubicacion::estaEnCobertura()`. Por eso el rectángulo es más grande que las cinco
     * localidades y no tiene por qué coincidir con ellas.
     *
     * @return array{suroeste: array{lat: float, lon: float}, noreste: array{lat: float, lon: float}}
     */
    public static function rectangulo(): array
    {
        return [
            'suroeste' => self::punto('cobertura.rectangulo.suroeste'),
            'noreste' => self::punto('cobertura.rectangulo.noreste'),
        ];
    }

    /**
     * Todo junto, como lo lee la app.
     *
     * @return array{provincia: string, localidades: list<string>, centro: array{lat: float, lon: float}, rectangulo: array{suroeste: array{lat: float, lon: float}, noreste: array{lat: float, lon: float}}}
     */
    public static function comoArray(): array
    {
        return [
            'provincia' => self::provincia(),
            'localidades' => self::localidades(),
            'centro' => self::centro(),
            'rectangulo' => self::rectangulo(),
        ];
    }

    /**
     * Un punto de la configuración.
     *
     * Cae a cero cuando falta, que es lo que hace que un `config/cobertura.php` incompleto se
     * note en el mapa en vez de tirar un 500 en el arranque de la app.
     *
     * @return array{lat: float, lon: float}
     */
    protected static function punto(string $clave): array
    {
        $punto = config($clave);

        if (! is_array($punto)) {
            return ['lat' => 0.0, 'lon' => 0.0];
        }

        return [
            'lat' => is_numeric($punto['lat'] ?? null) ? (float) $punto['lat'] : 0.0,
            'lon' => is_numeric($punto['lon'] ?? null) ? (float) $punto['lon'] : 0.0,
        ];
    }
}
