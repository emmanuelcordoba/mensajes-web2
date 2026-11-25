<?php

namespace App\Http\Resources\Api\ClienteApp\V2;

use App\Models\DireccionCliente;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Una dirección guardada, como la ve la app.
 *
 * ⚠️ **`id` y no `_id`.** El resto de los recursos de esta app manda `_id` porque así lo lee
 * la app publicada, y eso viene de que los ids eran de MongoDB. Acá no hay nada publicado que
 * lo pida —este endpoint es nuevo—, así que arrastrar el nombre sería copiar un resto de una
 * base de datos que ya no está. Lo que lo consume todavía no existe: se escribe en 7/8 y 8/8.
 *
 * ⚠️ **`en_cobertura` se calcula al leer, no se guarda.** La cobertura es configuración
 * (`config/cobertura.php`) y puede cambiar después de que el cliente guardó: una dirección de
 * hace seis meses puede haber quedado afuera sin que nadie la toque. Viaja para que la app la
 * muestre **deshabilitada y con el motivo** en vez de esconderla, que es peor: desaparecer sin
 * explicación parece un error de la app.
 *
 * ⚠️ **`lat`, `lon` y `place_id` viajan a propósito.** Es lo que le ahorra a la app volver a
 * geocodificar cuando el cliente elige una dirección guardada en el alta: con esto, el mapa y
 * la cotización salen directo. Son los datos del propio cliente sobre sus propias direcciones,
 * así que no hay nada que recortar como en SEC-14.
 *
 * @mixin DireccionCliente
 */
class DireccionDelCliente extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $peticion): array
    {
        return [
            'id' => $this->id,
            'etiqueta' => $this->etiqueta,

            // Los campos por separado, que es lo que el alta manda en el pedido...
            'calle_altura' => $this->calle_altura,
            'depto' => $this->depto,
            'localidad' => $this->localidad,
            'provincia' => $this->provincia,

            // ...y la misma cosa en una línea, que es lo que se muestra en la lista. Sale de
            // la misma función que usa el pedido, así que el cliente lee lo mismo en los dos
            // lados.
            'direccion' => $this->resource->comoTexto(),

            'lat' => $this->lat,
            'lon' => $this->lon,
            'place_id' => $this->place_id,

            'principal' => $this->principal,
            'en_cobertura' => $this->resource->estaEnCobertura(),
        ];
    }
}
