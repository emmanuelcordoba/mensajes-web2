<?php

namespace App\Support;

/**
 * Cómo se escribe una dirección en una sola línea.
 *
 * Existe porque el formato lo necesitan dos lados: el pedido, que guarda `direccion` y
 * `destino` ya armados en una columna de texto, y la dirección guardada del cliente, que
 * tiene que poder mostrarse igual y además mantener en sincronía `clientes.direccion`, que
 * es la que lee el panel. Dos copias de un formato se separan sin que nadie se entere, y
 * acá eso significaría que el mismo lugar se vea distinto según de dónde salga.
 */
class Direccion
{
    /**
     * «San Luis 312 3B, San Miguel de Tucumán»: calle y altura, el depto si vino, y la
     * localidad después de la coma.
     *
     * ⚠️ El sistema viejo pregunta `$request->has('direccion_origen_depto')`, y `has()` es
     * verdadero cuando la clave está aunque valga null: la app la manda siempre, así que la
     * dirección quedaba con un espacio de más antes de la coma. Acá se mira si tiene algo.
     */
    public static function armar(string $calleYAltura, ?string $depto, string $localidad): string
    {
        $depto = trim((string) $depto);

        return trim($calleYAltura).($depto === '' ? '' : ' '.$depto).', '.trim($localidad);
    }
}
