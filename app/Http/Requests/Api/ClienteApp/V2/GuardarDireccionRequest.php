<?php

namespace App\Http\Requests\Api\ClienteApp\V2;

use App\Http\Requests\Api\ClienteApp\V1\PeticionDeLaApp;

/**
 * Una dirección que el cliente quiere guardar.
 *
 * ⚠️ **Son cuatro campos, y tres de ellos son del cliente.** La localidad, la provincia y las
 * coordenadas **no se piden**: las resuelve el servidor a partir del `place_id`. Es lo que
 * vuelve real la validación de cobertura —si la localidad la mandara el teléfono, la
 * comprobación sería sobre lo que el propio cliente afirma—. Ver `DireccionesDelCliente`.
 *
 * ⚠️ **`calle_altura` es el texto que la persona vio y eligió**, no uno que el servidor
 * rearma. Google devuelve `formatted_address` completo —«San Luis 312, T4000 San Miguel de
 * Tucumán, Tucumán, Argentina»—, que no entra en 40 caracteres y repite la localidad; y armarlo
 * desde los componentes deja sin nada a un lugar sin altura, como un comercio o una plaza. El
 * texto para mostrar lo elige quien lo va a leer; lo que el sistema usa para decidir sale de
 * Google.
 *
 * ⚠️ **Los largos son los de la tabla, que son los del alta de pedidos**: `calle_altura` en
 * 40, `depto` en 10 (`CrearPedidoRequest`). Una dirección guardada tiene que entrar siempre en
 * un pedido.
 */
class GuardarDireccionRequest extends PeticionDeLaApp
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // El identificador que Google le da al lugar. Es lo único con lo que el servidor
            // puede volver a preguntar dónde queda.
            'place_id' => ['required', 'string', 'max:255'],

            'calle_altura' => ['required', 'string', 'max:40'],
            'depto' => ['nullable', 'string', 'max:10'],

            // Cómo le dice el cliente: «Local», «Depósito», «Casa de mamá».
            'etiqueta' => ['nullable', 'string', 'max:30'],
        ];
    }

    /**
     * Los campos nombrados como los ve la persona, igual que en el alta.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'place_id' => 'dirección',
            'calle_altura' => 'calle y altura',
            'depto' => 'departamento',
            'etiqueta' => 'nombre',
        ];
    }
}
