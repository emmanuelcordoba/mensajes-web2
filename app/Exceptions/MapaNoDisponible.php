<?php

namespace App\Exceptions;

use App\Support\Ubicacion;
use RuntimeException;

/**
 * Google Maps no contestó, o no está configurado.
 *
 * Existe para que la distancia no se invente nunca: quien la pide recibe esto y decide qué
 * hacer, y los dos caminos deciden distinto. Cotizar devuelve 503 —lo único que ese endpoint
 * hace es dar un precio, así que no hay a qué caer—. El alta crea el pedido igual, sin precio
 * y en «Sin asignar», para que lo cotice una persona desde el panel: que el proveedor de mapas
 * esté caído no le hace perder el alta al consumidor.
 *
 * ⚠️ **Y se lleva puesto lo que ya se había resuelto antes de la caída**, que es lo que arregla
 * el segundo defecto de API 6/7. «Google caído» no es un solo caso: si lo que falla es la
 * primera geocodificación no hay nada resuelto; si falla la segunda, el origen ya volvió con
 * sus coordenadas y su `place_id`; y si lo que falla es la RUTA, los dos extremos ya volvieron.
 * Antes el alta reemplazaba la cotización entera por nulos, así que un pedido que nacía en una
 * caída de Directions se guardaba **sin paradas habiendo pagado tres llamadas a Google** — y
 * esas paradas son lo que después deja recotizarlo desde el panel sin volver a geocodificar, y
 * lo que lo hace repetible.
 */
class MapaNoDisponible extends RuntimeException
{
    public ?Ubicacion $origen = null;

    public ?Ubicacion $destino = null;

    /**
     * La misma caída, diciendo además qué extremos ya estaban resueltos.
     *
     * ⚠️ Devuelve una excepción nueva y no se modifica a sí misma: la lanza `GoogleMaps`, que
     * no sabe nada del viaje, y la enriquece `CotizacionDeViaje`, que es el único que sabe
     * cuánto se alcanzó a resolver. Mantener el mensaje y la causa original es lo que hace que
     * el renglón del log siga diciendo qué fue lo que se cayó.
     */
    public function conLosExtremos(?Ubicacion $origen, ?Ubicacion $destino): self
    {
        $conExtremos = new self($this->getMessage(), (int) $this->getCode(), $this);

        $conExtremos->origen = $origen;
        $conExtremos->destino = $destino;

        return $conExtremos;
    }
}
