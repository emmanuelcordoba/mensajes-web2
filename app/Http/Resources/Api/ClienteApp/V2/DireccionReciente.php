<?php

namespace App\Http\Resources\Api\ClienteApp\V2;

use App\Models\ParadaPedido;
use App\Support\Momento;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un lugar que el cliente ya usó, como se lo ofrece el alta.
 *
 * La forma es a propósito casi la misma que `DireccionDelCliente`, para que la pantalla del
 * alta pueda pintar las guardadas y las recientes con el mismo componente: los campos por
 * separado para llenar el formulario, el texto de una línea para mostrar, y el punto para
 * cotizar sin volver a geocodificar.
 *
 * ⚠️ **No tiene `id`, ni `etiqueta`, ni `principal`**, porque no es una fila que el cliente
 * administre: es el recuerdo de un pedido. Para que tenga nombre y se quede, el cliente la
 * guarda, y ahí pasa a ser una `DireccionDelCliente` y deja de aparecer acá.
 *
 * ⚠️ **Y no tiene `en_cobertura`, que es la diferencia que importa.** En una dirección guardada
 * ese campo es honesto porque el servidor resolvió el `place_id` contra Google y guardó la
 * provincia que Google devolvió. Acá no: la localidad es la que escribió la persona en el alta
 * —`CrearPedidoRequest` la valida como texto de hasta 30 y nada más—, no se guarda provincia, y
 * el criterio de cobertura son las dos cosas. Emitir un `en_cobertura` calculado con la
 * provincia de la configuración sería afirmar algo que nadie comprobó, y encima en el campo que
 * la app usa para habilitar o deshabilitar la opción.
 *
 * Quien decide sigue siendo la cotización: el alta vuelve a cotizar con este `place_id` y ahí
 * la cobertura se comprueba de verdad. Una reciente que quedó fuera del área se rechaza en ese
 * momento, con su motivo.
 *
 * @mixin ParadaPedido
 */
class DireccionReciente extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $peticion): array
    {
        return [
            // Los campos por separado, que es lo que el alta manda en el pedido...
            'calle_altura' => $this->calle_altura,
            'depto' => $this->depto,
            'localidad' => $this->localidad,

            // ...y la misma cosa en una línea, con el mismo formato que `pedidos.direccion` y
            // que las guardadas, así el cliente lee lo mismo en los tres lados.
            'direccion' => $this->resource->comoTexto(),

            // ⚠️ Esto es lo que vuelve útil a la lista: con el `place_id` el alta cotiza
            // directo. Sin él habría que geocodificar el texto otra vez, que es una llamada a
            // Google por cada sugerencia que el cliente toca y una adivinanza sobre un texto
            // que ya fue ambiguo una vez.
            'lat' => $this->lat,
            'lon' => $this->lon,
            'place_id' => $this->place_id,

            // Cuándo la usó por última vez, para que la pantalla lo pueda mostrar y para que
            // el orden de la lista se entienda.
            'usada_en' => Momento::enApi($this->usada_en),
        ];
    }
}
