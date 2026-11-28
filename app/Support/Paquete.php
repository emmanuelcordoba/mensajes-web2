<?php

namespace App\Support;

/**
 * Qué se puede mandar en un pedido: el tipo de paquete y cuánto pesa.
 *
 * ⚠️ **Son listas cerradas, y hasta ahora no estaban en el servidor en ninguna parte.** Las
 * tiene escritas adentro la app de clientes —`alta.page.html`, dos grupos de radios— y el
 * servidor las aceptaba como texto libre de hasta 255 caracteres. Para la app eso alcanza,
 * porque la persona elige de una lista; para un consumidor externo no: sin la lista, la API
 * mete en la columna valores que el panel y el teléfono del cadete no saben mostrar, y nadie
 * se entera hasta que el cadete abre el pedido.
 *
 * ⚠️ **Los valores no se inventaron: se midieron.** El 2026-11-28, sobre los 971.357 pedidos
 * de producción, lo que hay cargado es exactamente esto y nada más:
 *
 *     Cajas               3.403      Hasta 10 kg        8.210
 *     Productos frágiles  2.802      Entre 10 y 20 kg     523
 *     Documentos          2.167
 *     Electrónica           361
 *
 * Y coincide con los radios de la app, así que la lista está completa y no es «lo que se usó
 * de una lista más larga».
 *
 * ⚠️ **El orden es el de la pantalla de la app**, no el de la frecuencia: si algún día esto se
 * le devuelve a un cliente para que lo muestre, tiene que poder pintarlo en el mismo orden en
 * el que la gente ya lo conoce.
 *
 * ⚠️ **El alta de la app NO se cambió para validar contra esto, y es a propósito.** Hay
 * teléfonos con versiones viejas en la calle: el día que una versión nueva agregue una opción,
 * un servidor que valide contra esta lista le rechaza los pedidos a la app antes de que nadie
 * actualice el servidor. El lugar donde eso se resuelve es el endpoint de configuración, que
 * ya existe para que la app pregunte el área de cobertura en lugar de tenerla escrita adentro;
 * sumar estas listas ahí es su propia tarea.
 */
final class Paquete
{
    /** @var list<string> */
    public const TIPOS = [
        'Documentos',
        'Cajas',
        'Productos frágiles',
        'Electrónica',
    ];

    /** @var list<string> */
    public const PESOS = [
        'Hasta 10 kg',
        'Entre 10 y 20 kg',
    ];

    /** Las dos listas como las lee una persona, para los mensajes de error. */
    public static function tiposComoTexto(): string
    {
        return implode(', ', self::TIPOS);
    }

    public static function pesosComoTexto(): string
    {
        return implode(', ', self::PESOS);
    }
}
