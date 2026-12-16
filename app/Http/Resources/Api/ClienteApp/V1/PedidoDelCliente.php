<?php

namespace App\Http\Resources\Api\ClienteApp\V1;

use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Services\FotosDePerfil;
use App\Support\Momento;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un pedido como lo leen las pantallas del cliente.
 *
 * ⚠️ **Los campos salen de leer las plantillas, porque esta app no declara tipos.** Esto es
 * el contrato medido:
 *
 *     el listado        numero, created_at, estado, valor        (listado.page.html:13-24)
 *     el detalle        + direccion, destino, garantia, telefono, detalle
 *                                                                (pedido.page.html:7-85)
 *     el cadete         nombres, apellidos, numero_movil, user.foto, y SÓLO cuando el
 *                       pedido está «En curso»                   (pedido.page.html:87-99)
 *
 * ⚠️ **`estado` viaja con la palabra en castellano** —«Sin asignar», «Cotizado», «En curso»—
 * porque las dos pantallas la comparan con un `===` contra esos literales, que están
 * escritos en los teléfonos. No es un código interno que se pueda renombrar.
 *
 * ⚠️ **Del cadete salen cuatro campos y el sistema viejo mandaba el cadete entero**: DNI,
 * teléfono, dirección, saldo, deuda y el token de notificaciones, más su cuenta con el email.
 * Allá ya se había recortado con `setVisible()`, que es la lista correcta aplicada en el
 * lugar frágil: cualquier consulta que no pase por ese método vuelve a mandar todo. Acá la
 * lista es la forma de la respuesta. Ver SEC-14.
 *
 * ⚠️ **Y el cadete sólo viaja cuando el pedido está en curso**, que es lo único que la
 * pantalla dibuja. Mientras está asignado y sin confirmar, quién lo tiene no es asunto del
 * cliente.
 *
 * ⚠️ **`user` no se emite.** Es quién cargó el pedido, y si lo cargó el panel es un empleado
 * con su email. La app no lo lee.
 *
 * @mixin Pedido
 */
class PedidoDelCliente extends JsonResource
{
    /** Si esta respuesta trae el prellenado para «pedir otro igual». Ver `conRepetir()`. */
    protected bool $conElPrellenado = false;

    /**
     * Pide que la respuesta incluya `repetir`.
     *
     * ⚠️ **Sólo lo usa el detalle, y es a propósito.** Este recurso sirve a las dos pantallas,
     * y el listado de un cliente habitual son cientos de pedidos: ponerle a cada uno los dos
     * extremos desarmados multiplicaría la respuesta por un dato que esa pantalla no dibuja. El
     * botón está en el detalle, que es un pedido solo.
     */
    public function conRepetir(): static
    {
        $this->conElPrellenado = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $peticion): array
    {
        return [
            '_id' => (string) $this->id,
            'numero' => $this->numero,
            'estado' => $this->estado,
            'direccion' => $this->direccion,
            'destino' => $this->destino,
            'telefono' => $this->telefono,
            'responsable' => $this->responsable,
            'detalle' => $this->detalle,
            // Texto y sin los ceros de atrás: las dos pantallas lo imprimen tal cual.
            'valor' => Pedido::montoParaMostrar($this->valor),
            'garantia' => Pedido::montoParaMostrar($this->garantia),
            'created_at' => Momento::enApi($this->created_at),
            'updated_at' => Momento::enApi($this->updated_at),
            'cadete' => $this->elCadete(),

            // ⚠️ Una clave nueva en una respuesta que ya lee la app publicada. Es aditiva y por
            // eso entra: las pantallas leen las claves que conocen y ésta la ignoran. Lo que no
            // se podría hacer es cambiar o sacar una de las de arriba.
            ...($this->conElPrellenado ? ['repetir' => $this->elPrellenado()] : []),
        ];
    }

    /**
     * Lo que hace falta para volver a pedir lo mismo, o null si este pedido no se puede
     * repetir.
     *
     * ⚠️ **No viaja el precio, y es la decisión que más importa de esta función.** El de un
     * pedido de la semana pasada no vale hoy: la tarifa cambia y la distancia se recalcula. El
     * alta vuelve a cotizar siempre, y mostrar el precio viejo como si valiera sería peor que
     * no ofrecer la función.
     *
     * ⚠️ **Hace falta el `place_id` de los dos extremos**, no las coordenadas. Es lo que deja
     * que el alta vuelva a cotizar por el mismo camino que la primera vez: la app le pasa a
     * Directions un `place_id`, y un `place_id` de un comercio conoce su acceso mientras que un
     * par de coordenadas se engancha al segmento de calle más cercano. Repetir un pedido con
     * coordenadas podría dar otra ruta y otro precio que el original.
     *
     * ⚠️ **Entonces en los pedidos anteriores a 3/8 esto es null**, que son los 971.357 que ya
     * existen más todos los que siga mandando la app publicada, que no manda el punto. Que el
     * botón no aparezca es mejor que que aparezca y falle, y por eso el campo viaja igual: la
     * pantalla necesita saberlo al dibujar, no al tocar.
     *
     * @return array<string, mixed>|null
     */
    protected function elPrellenado(): ?array
    {
        $pedido = $this->resource;
        $origen = $pedido->origen();
        $destino = $pedido->destino();

        if ($origen?->place_id === null || $destino?->place_id === null) {
            return null;
        }

        return [
            'origen' => self::elExtremo($origen),
            'destino' => self::elExtremo($destino),
            'tipo_paquete' => $pedido->tipo_paquete,
            'peso_paquete' => $pedido->peso_paquete,
            'retorno_origen' => $pedido->retorno_origen,
            'responsable' => $pedido->responsable,
        ];
    }

    /**
     * Un extremo con la misma forma que una dirección reciente o guardada, para que la pantalla
     * del alta lo cargue igual que si el cliente lo hubiera elegido de una lista.
     *
     * @return array<string, mixed>
     */
    protected static function elExtremo(ParadaPedido $parada): array
    {
        return [
            'calle_altura' => $parada->calle_altura,
            'depto' => $parada->depto,
            'localidad' => $parada->localidad,
            'direccion' => $parada->comoTexto(),
            'lat' => $parada->lat,
            'lon' => $parada->lon,
            'place_id' => $parada->place_id,
        ];
    }

    /**
     * El cadete, sólo si el pedido está en curso.
     *
     * @return array<string, mixed>|null
     */
    protected function elCadete(): ?array
    {
        if ($this->resource->estado !== Pedido::ESTADO_EN_CURSO) {
            return null;
        }

        // ⚠️ `Pedido::$cadete` es nullable porque `Cadete` usa SoftDeletes: con el cadete
        // dado de baja la relación no lo devuelve, y el sistema viejo hacía
        // `$pedido->cadete->user` sin mirar.
        $cadete = $this->resource->cadete;

        if ($cadete === null) {
            return null;
        }

        return [
            '_id' => (string) $cadete->id,
            'numero_movil' => $cadete->numero_movil,
            'nombres' => $cadete->nombres,
            'apellidos' => $cadete->apellidos,
            'user' => [
                '_id' => (string) $cadete->user_id,
                // La plantilla hace `<img [src]="pedido.cadete.user.foto">`, así que acá va
                // una URL firmada y no el base64 que guardaba la columna vieja.
                'foto' => FotosDePerfil::url($cadete->user?->foto?->ruta_archivo),
            ],
        ];
    }
}
