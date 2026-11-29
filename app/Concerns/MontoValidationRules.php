<?php

namespace App\Concerns;

use App\Services\Cotizador;
use App\Support\Monto;

/**
 * El techo de los montos que llegan de afuera, para los dos consumidores que los reciben.
 *
 * ⚠️ **Sin esto son un 500.** `pedidos.valor`, `pedidos.garantia` y `pedidos.valor_declarado`
 * son `numeric(12,2)`, y los tres campos se validaban `numeric|min:1` sin `max`: un monto de
 * catorce dígitos entraba a la validación, llegaba al insert y PostgreSQL lo rechazaba con
 * «numeric field overflow». Una validación que falta contestando como si el servidor se
 * hubiera roto — y con `APP_DEBUG` prendido, con el host y la base en el cuerpo.
 *
 * ⚠️ **Y en el endpoint de cotización el mismo monto daba 200 con un precio de catorce
 * dígitos**, porque ahí no hay insert que lo frene. La misma entrada, dos respuestas
 * distintas y ninguna correcta.
 *
 * ⚠️ **Son dos topes y no uno.** El del monto que sólo se guarda es el de la columna; el de
 * la garantía es más bajo, porque la garantía además SUMA al precio y tiene que dejar lugar
 * para lo que la tarifa le pone encima. Ver `Cotizador::garantiaMaxima()`.
 */
trait MontoValidationRules
{
    /** El tope de un monto que se guarda y nada más. */
    protected function topeDelMonto(): string
    {
        return 'max:'.Monto::maximo();
    }

    /** El tope de un monto que además mueve el precio. */
    protected function topeDeLaGarantia(): string
    {
        return 'max:'.Cotizador::garantiaMaxima();
    }

    /**
     * El mensaje del tope de un campo, con el máximo escrito como lo lee una persona.
     *
     * ⚠️ **El mensaje tiene que decir el número.** `lang/es/validation.php` está a propósito
     * incompleto y no traduce `max`, así que sin esto el tercero recibe la frase en inglés de
     * Laravel; y un «el monto es demasiado grande» sin la cifra deja a quien integra
     * probando a ver dónde está el límite.
     *
     * @return array<string, string>
     */
    protected function mensajeDelTope(string $campo, ?string $maximo = null): array
    {
        $maximo ??= Monto::maximo();

        return [$campo.'.max' => 'El monto máximo es $ '.Monto::comoTexto($maximo).'.'];
    }
}
