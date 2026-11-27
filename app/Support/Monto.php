<?php

namespace App\Support;

/**
 * Cuánta plata entra en una columna de dinero.
 *
 * ⚠️ **El tope sale de la columna y se calcula, no se escribe.** Es lo mismo que hace
 * `PeticionDeLaApi::largoMaximoDeDireccion()` con el largo de la dirección, y por el mismo
 * motivo: un número escrito a mano en una validación se desincroniza de la columna sin que
 * nadie se entere, y el día que se desincroniza no falla una prueba sino un pedido en
 * producción. Acá se escribe la forma de la columna —`numeric(12,2)`— y el valor se deriva.
 *
 * ⚠️ **Y lo que de verdad lo mantiene honesto es una prueba que lee el esquema**: compara
 * estas dos constantes contra `information_schema` para las once columnas de `COLUMNAS`. Si
 * alguien agranda `pedidos.valor` y no toca esto, la prueba lo dice.
 *
 * ⚠️ **Toda la plata de este sistema tiene la misma forma.** Las once columnas numéricas del
 * esquema son `numeric(12,2)`: las tres de `pedidos`, las cinco de `cadetes`, las dos de
 * `cobranza_saldo_movimientos` y la de `montos_semanales`. Por eso esto es un solo lugar y no
 * uno por tabla — y por eso `COLUMNAS` las nombra todas, aunque hoy sólo cuatro reciban
 * valores de afuera.
 *
 * ⚠️ **PostgreSQL REDONDEA antes de comprobar el rango.** El error no es «mayor que el
 * máximo» sino *«must round to an absolute value less than 10^10»*, así que `9999999999.999`
 * también revienta: redondea a 10^10. Por eso el tope se compara sobre el valor numérico
 * completo y no sobre los dígitos enteros.
 */
final class Monto
{
    /** La precisión de toda columna de dinero del esquema: `numeric(12,2)`. */
    public const DIGITOS = 12;

    public const DECIMALES = 2;

    /**
     * Las columnas que esto describe, para que la prueba del esquema sepa cuáles mirar.
     *
     * @var list<string>
     */
    public const COLUMNAS = [
        'pedidos.valor',
        'pedidos.garantia',
        'pedidos.valor_declarado',
        'cadetes.cobranza_saldo',
        'cadetes.monto_deuda',
        'cadetes.monto_pagado_efectivo',
        'cadetes.monto_pagado_tickets',
        'cadetes.monto_semanal',
        'cobranza_saldo_movimientos.monto',
        'cobranza_saldo_movimientos.saldo_parcial',
        'montos_semanales.monto',
    ];

    /**
     * El mayor monto que entra: 9999999999.99.
     *
     * @return numeric-string
     */
    public static function maximo(): string
    {
        $enteros = self::DIGITOS - self::DECIMALES;

        return str_repeat('9', $enteros).'.'.str_repeat('9', self::DECIMALES);
    }

    /**
     * El mayor monto que entra, en pesos enteros: 9999999999.
     *
     * Para los campos que se cargan sin centavos —la carga de saldo del mostrador—, donde un
     * tope con decimales sería un número que la propia regla `integer` ya no acepta.
     */
    public static function maximoEntero(): int
    {
        return (int) str_repeat('9', self::DIGITOS - self::DECIMALES);
    }

    /**
     * El mismo monto como lo lee una persona: 9.999.999.999,99.
     *
     * ⚠️ Sin pasar por un float. `number_format()` recibe un `float`, y un monto de doce
     * dígitos está en el borde de lo que un double representa exacto: el mensaje de error
     * diría un número distinto del que la validación compara.
     */
    public static function comoTexto(string $monto): string
    {
        [$enteros, $decimales] = array_pad(explode('.', $monto, 2), 2, '');

        $decimales = str_pad(substr($decimales, 0, self::DECIMALES), self::DECIMALES, '0');

        $signo = str_starts_with($enteros, '-') ? '-' : '';
        $enteros = ltrim($enteros, '-');

        $conPuntos = strrev(implode('.', str_split(strrev($enteros), 3)));

        return $signo.$conPuntos.','.$decimales;
    }
}
