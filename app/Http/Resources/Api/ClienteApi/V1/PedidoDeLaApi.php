<?php

namespace App\Http\Resources\Api\ClienteApi\V1;

use App\Models\Pedido;
use App\Support\Momento;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * El pedido que la API devuelve al consumidor que lo creó.
 *
 * ⚠️ **Lista explícita, y el sistema viejo devolvía el modelo entero.** Acá no hay una app
 * publicada que imponga la forma —la API no tiene tráfico desde el 2021 (DEP-3)— así que lo
 * que viaja es lo que un consumidor necesita para seguir su pedido: qué número es, en qué
 * estado está, qué se va a entregar y dónde, y cuánto sale.
 *
 * ⚠️ **`cadete_id` y `user_id` no salen.** Quién lo lleva es un dato interno; el consumidor
 * tiene el número de pedido para preguntar por teléfono.
 *
 * ⚠️ **`estado` es el valor CRUDO del servidor, y es parte del contrato.** Son los de
 * `Pedido::ESTADO_*` tal cual: «Sin asignar», «Aceptado», «Asignado», «En curso»,
 * «Finalizado», «Rechazado», «Cancelado». No son los cinco agrupados que ve el cliente en la
 * app —ésos son el texto de una pantalla y cambian cuando cambia la pantalla—: un consumidor
 * externo necesita el valor estable, aunque sea en castellano y con espacios. La lista cerrada
 * va en la documentación (API 7/7).
 *
 * ⚠️ **Y `costo` puede venir en null y después tener valor.** Un pedido que entró cuando
 * Google estaba caído nace sin precio para que lo cotice una persona (ver
 * `PedidoController::store`), así que es exactamente uno de los motivos por los que el
 * consumidor necesita poder consultar: el precio aparece más tarde.
 *
 * @mixin Pedido
 */
class PedidoDeLaApi extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $peticion): array
    {
        return [
            'id' => $this->id,
            'numero' => $this->numero,
            // ⚠️ Vuelve la referencia que el consumidor mandó, y no es redundante: es cómo
            // confirma que el pedido que recibe es el que él nombró así. En un reenvío es lo
            // único que ata su petición a la respuesta.
            'referencia_externa' => $this->referencia_externa,
            'estado' => $this->estado,
            'origen' => $this->nombre_cliente,
            'direccion_origen' => $this->direccion,
            'destino' => $this->responsable,
            'direccion_destino' => $this->destino,
            'destino_telefono' => $this->telefono,
            'aclaracion_adicional' => $this->detalle,
            'gastronomia' => $this->gastronomia,
            'retorno_origen' => $this->retorno_origen,
            'envia_dinero_monto' => Pedido::montoParaMostrar($this->garantia),

            // Vuelven los tres que antes el alta descartaba en silencio: es cómo el consumidor
            // confirma que de verdad llegaron. Ver API 6/7.
            'tipo_paquete' => $this->tipo_paquete,
            'peso_paquete' => $this->peso_paquete,
            'valor_declarado' => Pedido::montoParaMostrar($this->valor_declarado),
            // Null cuando el servicio de mapas no estaba: el pedido entró sin precio para que
            // lo cotice una persona.
            'costo' => Pedido::montoParaMostrar($this->valor),
            'created_at' => Momento::enApi($this->created_at),
        ];
    }
}
