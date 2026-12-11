<?php

namespace App\Services;

use App\Models\Configuracion;
use App\Models\Pedido;
use App\Support\Monto;
use RuntimeException;

/**
 * Cuánto sale un viaje: la tarifa, tal como la calcula el sistema viejo.
 *
 * Es el `Pedido::cotizar()` de allá, palabra por palabra en su aritmética, y por eso vale
 * la pena decir qué cobra: un mínimo, después tantos kilómetros por un precio que cambia
 * a partir del quinto, un porcentaje encima si el cadete vuelve al origen, y un adicional
 * por cada mil pesos de garantía.
 *
 * Lo usan el alta de pedidos del panel —que lo pide por su propia ruta cuando las dos
 * direcciones salieron de Google y hay una distancia— y, en el sistema viejo, también la
 * app del cliente y la API. Acá es un servicio y no un método del modelo porque es una
 * regla de precios que lee configuraciones, no algo que un pedido sepa de sí mismo.
 *
 * ⚠️ **La aritmética se replica exacta, con sus bordes raros incluidos**, porque es plata
 * que la oficina ya conoce de memoria y un peso de diferencia es un reclamo:
 *
 * - Los kilómetros se **truncan**: 4.999 metros son 4 km, así que 4.999 m todavía paga la
 *   tarifa corta y 5.000 m paga la larga.
 * - El mínimo no es un piso que se suma: reemplaza al costo por distancia cuando éste no
 *   llega. Después el retorno se calcula sobre el número que quedó, mínimo incluido.
 * - La garantía suma sólo si pasa de 1.000, y por cada mil **enteros**: 1.000 no suma nada,
 *   1.999 suma uno solo.
 *
 * ⚠️ **Las cuentas van con `bc` y no con float.** El sistema viejo las hace en coma
 * flotante y escribe el resultado en una columna `NUMERIC(12,2)`; acá se hacen en decimal
 * y se redondea al final a los dos decimales que la columna guarda. Para los valores de
 * producción —costos enteros y porcentajes enteros— las dos cuentas dan el mismo número;
 * la diferencia aparecería recién con un costo de muchos decimales, y entonces el bueno es
 * éste. Ver el `casts()` de `Pedido` y `Configuracion::valor()`.
 *
 * ⚠️ **Frena si falta una configuración**, por `Configuracion::numeroCrudo()`. En el
 * sistema viejo una clave ausente daba «Attempt to read property on null» en medio de la
 * cuenta, sin decir cuál faltaba, y el pedido se podía llegar a guardar con precio cero.
 */
class Cotizador
{
    /** Las seis claves que necesita la tarifa, para poder decir cuál falta. */
    public const CLAVES = [
        'COSTO_MINIMO',
        'COSTO_POR_KM',
        'COSTO_POR_KM_5KM',
        'COSTO_RETORNO',
        'COSTO_RETORNO_5KM',
        'COSTO_GARANTIA',
    ];

    /** Desde cuántos kilómetros rige la tarifa larga. */
    public const KILOMETROS_DE_TARIFA_LARGA = 5;

    /** Desde cuánta garantía se empieza a cobrar el adicional, sin incluirla. */
    public const GARANTIA_SIN_CARGO = '1000';

    /** Cada cuántos pesos de garantía se cobra el adicional una vez. */
    public const PASO_DE_GARANTIA = '1000';

    /**
     * La tarifa de un viaje de tantos metros.
     *
     * @param  int  $metros  Lo que contesta Google Directions: metros, no kilómetros.
     * @param  string|null  $garantia  Lo que el cadete lleva en mano, como lo guarda la columna.
     * @return numeric-string
     */
    public function cotizar(int $metros, bool $retornoOrigen = false, ?string $garantia = null): string
    {
        // ⚠️ Truncado y no redondeado, como el `floor()` viejo. Un viaje de 0 a 999 metros
        // no paga distancia y se queda en el mínimo.
        $kilometros = max(0, intdiv($metros, 1000));
        $tarifaCorta = $kilometros < self::KILOMETROS_DE_TARIFA_LARGA;

        $porDistancia = bcmul(
            (string) $kilometros,
            Configuracion::numeroCrudo($tarifaCorta ? 'COSTO_POR_KM' : 'COSTO_POR_KM_5KM'),
            4
        );

        $minimo = Configuracion::numeroCrudo('COSTO_MINIMO');

        // El mínimo REEMPLAZA al costo por distancia; no se suman.
        $total = bccomp($porDistancia, $minimo, 4) < 0 ? $minimo : $porDistancia;

        if ($retornoOrigen) {
            $porcentaje = Configuracion::numeroCrudo(
                $tarifaCorta ? 'COSTO_RETORNO' : 'COSTO_RETORNO_5KM'
            );

            // Sobre el total que quedó, mínimo incluido: es lo que hace el sistema viejo.
            $total = bcadd($total, bcmul($total, bcdiv($porcentaje, '100', 8), 4), 4);
        }

        $total = bcadd($total, $this->porLaGarantia($garantia), 4);

        return self::conDosDecimales($total);
    }

    /**
     * De qué está hecho el precio de ese viaje, para poder mostrárselo a quien lo pide.
     *
     * ⚠️ **Existe porque la app no puede calcular esto sola, y la tentación es que lo haga.**
     * Para que el teléfono pueda decir «el retorno suma $1.800» al lado del interruptor
     * necesita el número, y el número no sale de multiplicar dos constantes: el retorno es un
     * porcentaje sobre el total —mínimo incluido— cuyo valor cambia a partir de los 5 km, y
     * la garantía se cobra por cada mil ENTEROS pasando los 1.000. Mandarle los parámetros
     * sería tener la tarifa escrita en dos lugares, y el día que la oficina cambie una
     * configuración el teléfono mostraría un precio y el servidor cobraría otro. Así que las
     * cuentas se hacen una sola vez, acá, y lo que viaja es el resultado.
     *
     * ⚠️ **Las tres partes suman EXACTO el total, y no es casualidad: es telescópica.** Cada
     * una es la diferencia entre dos cotizaciones ya redondeadas, encadenadas, así que los
     * redondeos intermedios se cancelan entre sí:
     *
     *     base                      = c(sin nada)
     *     + retorno    (si se pidió) = c(con retorno) - c(sin nada)
     *     + garantia                 = c(todo)        - c(con las opciones, sin garantía)
     *     ------------------------------------------------------------------
     *                                = c(todo)        = el costo que se cobra
     *
     * Restar porcentajes aparte y redondear cada uno por su cuenta daría una diferencia de
     * un centavo en algún borde, y un peso de diferencia en un precio es un reclamo.
     *
     * ⚠️ **`retorno` viaja siempre, esté pedido o no.** Es a propósito: es lo que la app
     * muestra ANTES de que lo prendan, que es el único momento en el que sirve saberlo.
     *
     * @param  int  $metros  Lo que contesta Google Directions, igual que `cotizar()`.
     * @param  string|null  $garantia  Lo que el cadete lleva en mano, como lo guarda la columna.
     * @return array{base: numeric-string, retorno: numeric-string, garantia: numeric-string}
     */
    public function desglose(int $metros, bool $retornoOrigen = false, ?string $garantia = null): array
    {
        $pelado = $this->cotizar($metros);
        $conRetorno = $this->cotizar($metros, true);

        // El total que dan las opciones elegidas sin la garantía: el eslabón del medio.
        $sinGarantia = $retornoOrigen ? $conRetorno : $pelado;

        return [
            'base' => $pelado,
            'retorno' => bcsub($conRetorno, $pelado, 2),
            'garantia' => bcsub($this->cotizar($metros, $retornoOrigen, $garantia), $sinGarantia, 2),
        ];
    }

    /**
     * La garantía más grande que se puede recibir sin que el precio se salga de la columna.
     *
     * ⚠️ **No alcanza con que la garantía entre en `pedidos.garantia`**, y es la parte que no
     * se ve: la garantía SUMA al costo —`COSTO_GARANTIA` por cada mil enteros—, así que una
     * garantía que entra en su columna puede producir un `pedidos.valor` que no. Con los
     * valores de producción el tope termina siendo el de la columna y esto no recorta nada;
     * el día que `COSTO_GARANTIA` suba de golpe, recorta solo.
     *
     * ⚠️ **Reserva el costo base más chico que puede tener una cotización**: el mínimo, con
     * el retorno más caro aplicado. Un viaje más largo tiene una base mayor, pero para que la
     * DISTANCIA sola desborde la columna harían falta millones de kilómetros y las dos puntas
     * tienen que caer en las cinco localidades de la cobertura. La garantía es la única
     * entrada de este cálculo que llega sin techo desde afuera, y es la que se acota.
     *
     * ⚠️ **Si falta una configuración, el tope es el de la columna y no explota.** El resto
     * del servicio frena a propósito cuando falta una clave, pero esto corre en la VALIDACIÓN
     * de cada petición: tirar acá convertiría una configuración ausente en un 500 para todo
     * el que pida algo, incluso sin mandar plata. El cálculo sigue frenando igual unas líneas
     * después, así que nada queda tapado.
     *
     * @return numeric-string
     */
    public static function garantiaMaxima(): string
    {
        $deLaColumna = Monto::maximo();

        try {
            $porCadaMil = Configuracion::numeroCrudo('COSTO_GARANTIA');
            $base = self::baseReservada();
        } catch (RuntimeException) {
            return $deLaColumna;
        }

        // Sin adicional por garantía, lo único que la acota es la columna.
        if (bccomp($porCadaMil, '0', 4) <= 0) {
            return $deLaColumna;
        }

        $paraElAdicional = bcsub($deLaColumna, $base, 2);

        if (bccomp($paraElAdicional, '0', 2) <= 0) {
            return '0.00';
        }

        // Cuántos miles caben, y hasta dónde llega ese mismo mil: la tarifa cuenta miles
        // ENTEROS, así que 1.999 paga lo mismo que 1.000 y puede entrar completo.
        $miles = bcdiv($paraElAdicional, $porCadaMil, 0);
        $tope = bcadd(bcmul($miles, self::PASO_DE_GARANTIA, 2), '999.99', 2);

        return bccomp($tope, $deLaColumna, 2) < 0 ? $tope : $deLaColumna;
    }

    /**
     * El costo base más chico que puede salir de una cotización: el mínimo, con retorno.
     *
     * @return numeric-string
     */
    protected static function baseReservada(): string
    {
        $minimo = Configuracion::numeroCrudo('COSTO_MINIMO');

        // El retorno más caro de los dos, porque reservar de menos es el error que importa.
        $corto = Configuracion::numeroCrudo('COSTO_RETORNO');
        $largo = Configuracion::numeroCrudo('COSTO_RETORNO_5KM');
        $porcentaje = bccomp($corto, $largo, 4) >= 0 ? $corto : $largo;

        return bcadd($minimo, bcmul($minimo, bcdiv($porcentaje, '100', 8), 4), 2);
    }

    /**
     * El total, redondeado a lo que guarda la columna.
     *
     * ⚠️ `bcmath` TRUNCA, no redondea: sumar medio centavo antes de cortar es cómo se
     * redondea al alza sin pasar por un float. Los precios no son negativos —todos los
     * costos y los kilómetros son positivos—, así que no hace falta el caso simétrico.
     *
     * @param  numeric-string  $valor
     * @return numeric-string
     */
    protected static function conDosDecimales(string $valor): string
    {
        return bcadd($valor, '0.005', 2);
    }

    /**
     * El adicional por llevar plata en mano.
     *
     * @return numeric-string
     */
    protected function porLaGarantia(?string $garantia): string
    {
        if ($garantia === null || ! is_numeric($garantia)) {
            return '0.00';
        }

        $monto = Pedido::comoMonto($garantia);

        // ⚠️ Estrictamente mayor, como el `> 1000` viejo: una garantía de exactamente mil
        // no suma nada.
        if (bccomp($monto, self::GARANTIA_SIN_CARGO, 2) <= 0) {
            return '0.00';
        }

        // Miles enteros: 1.999 cuenta una vez, no una y pico.
        $miles = bcdiv($monto, self::PASO_DE_GARANTIA, 0);

        return bcmul($miles, Configuracion::numeroCrudo('COSTO_GARANTIA'), 4);
    }
}
