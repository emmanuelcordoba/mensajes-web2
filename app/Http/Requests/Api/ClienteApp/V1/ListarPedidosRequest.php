<?php

namespace App\Http\Requests\Api\ClienteApp\V1;

use App\Services\PedidoDelClienteApp;

/**
 * Los dos parámetros con que la app pide una página del listado.
 *
 * ⚠️ **Los dos son opcionales, y eso es el contrato.** La app publicada no manda ninguno y
 * tiene que seguir recibiendo su historial: por eso acá no hay nada `required` y por eso
 * `getpedidos` no cambió de URL ni de verbo. Una app nueva manda `limite` y `antes_de` y
 * recibe páginas.
 *
 * ⚠️ **`limite` tiene máximo.** Sin él, `?limite=999999` sería la forma de volver al problema
 * que esto vino a arreglar, con la diferencia de que ahora el servidor lo estaría ofreciendo.
 */
class ListarPedidosRequest extends PeticionDeLaApp
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'limite' => [
                'sometimes',
                'integer',
                'min:1',
                'max:'.PedidoDelClienteApp::MAXIMO_POR_PAGINA,
            ],

            // El id del último pedido que la app ya tiene. Que sea de este cliente lo
            // comprueba el servicio: un id ajeno no corre el cursor en vez de dar error, así
            // que no sirve para averiguar si un pedido existe.
            'antes_de' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'limite' => 'cantidad',
            'antes_de' => 'cursor',
        ];
    }
}
