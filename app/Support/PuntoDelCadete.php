<?php

namespace App\Support;

use App\Models\Cadete;

/**
 * El cadete como lo dibuja el mapa, con la antigüedad de su posición.
 *
 * ⚠️ **La frescura es el dato que faltaba.** La tabla guardaba dónde está el cadete y no
 * cuándo lo dijo, así que el mapa pintaba igual al que está parado en una esquina hace tres
 * minutos y al que dejó de mandar hace 57 días. Desde la oficina se veían idénticos, y por
 * eso «no llega la ubicación» y «el cadete está quieto» eran la misma pantalla.
 *
 * ⚠️ **El corte vive acá y no en el frontend**: lo dibujan dos pantallas —el Mapa del menú
 * y el detalle de un cadete de la cola, en Inicio— y las dos tienen que estar de acuerdo.
 * Antes cada controlador armaba el arreglo por su cuenta, con los mismos cinco campos
 * escritos dos veces.
 *
 * ⚠️ **Y desde el seguimiento son tres pantallas, una de ellas de un cliente.** La app de
 * clientes muestra dónde está el cadete mientras lleva su pedido, y cuenta los minutos con
 * este mismo corte: ver `SeguimientoDelPedido`, que usa `minutosDesdeLaUltima()` y
 * `MINUTOS_PARA_QUEDAR_VIEJA` pero arma su propia respuesta, porque de este arreglo no puede
 * viajarle ni el móvil ni el vehículo.
 */
class PuntoDelCadete
{
    /**
     * A partir de cuántos minutos sin novedades la posición se considera vieja.
     *
     * ⚠️ **La app ya tiene latido, y por eso este número ahora quiere decir algo.** Manda
     * cada 20 metros o cada 3 minutos, lo que pase primero —`distanceFilter` y `LATIDO_MS`
     * en `backgroundgeolocation.service.ts`—, así que un cadete parado en una esquina sigue
     * diciendo «sigo acá». Diez minutos son tres latidos perdidos: cuando se pasa de acá, el
     * teléfono dejó de hablar.
     *
     * ⚠️ El comentario que estaba decía 50 metros y «no tiene latido», que era cierto cuando
     * se escribió. Mientras lo fue, este corte no distinguía al cadete quieto del teléfono
     * roto, y por eso era holgado; hoy podría bajar, y lo que lo sostiene en diez es que el
     * latido tarda hasta un minuto más en caer —mira el reloj cada minuto— y que la app vieja
     * sigue publicada en teléfonos que no actualizaron.
     *
     * ⚠️ Y lo mira además el seguimiento que ve el cliente, no sólo el panel: bajarlo le
     * cambia el cartel a la app de clientes. Ver `SeguimientoDelPedido`.
     */
    public const MINUTOS_PARA_QUEDAR_VIEJA = 10;

    /**
     * @return array<string, mixed>
     */
    public static function de(Cadete $cadete): array
    {
        $minutos = self::minutosDesdeLaUltima($cadete);

        return [
            'movil' => $cadete->numero_movil,
            // Son coordenadas, no plata: acá el float es el tipo que corresponde.
            'lat' => $cadete->ubicacion_lat,
            'lon' => $cadete->ubicacion_lon,
            'vehiculo' => $cadete->tipo_vehiculo,
            'con_pedido' => $cadete->estado === Cadete::ESTADO_CON_PEDIDO_APP,
            'hace_minutos' => $minutos,
            // ⚠️ **Sin fecha también es vieja.** Son las posiciones que ya estaban
            // guardadas cuando se agregó la columna: de ésas no sabemos el cuándo, y
            // darlas por frescas es exactamente el error que esto vino a arreglar.
            'vieja' => $minutos === null || $minutos >= self::MINUTOS_PARA_QUEDAR_VIEJA,
        ];
    }

    /** Cuántos minutos enteros pasaron desde la última posición, o null si no hay fecha. */
    public static function minutosDesdeLaUltima(Cadete $cadete): ?int
    {
        if ($cadete->ubicacion_actualizada_en === null) {
            return null;
        }

        return (int) $cadete->ubicacion_actualizada_en->diffInMinutes(now(), absolute: true);
    }
}
