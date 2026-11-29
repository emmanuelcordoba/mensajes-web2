<?php

namespace App\Http\Requests\Api\ClienteApp\V2;

use App\Http\Requests\Api\ClienteApp\V1\PeticionDeLaApp;

/**
 * Lo que se puede cambiar de una dirección ya guardada: cómo se llama y el depto.
 *
 * ⚠️ **La dirección en sí no se edita acá, y no es una limitación: es lo correcto.** Cambiarla
 * sin volver a elegirla dejaría el texto diciendo una cosa y el `place_id`, las coordenadas y
 * la localidad diciendo otra, o sea una dirección que miente —que es justamente lo que la
 * tabla de 1/8 está hecha para que no pase—. Cambiar de dirección es elegirla de nuevo en el
 * buscador.
 *
 * ⚠️ **`principal` tampoco se manda acá.** Es su propio endpoint, porque son dos escrituras
 * que tienen que ir juntas. Ver `DireccionesDelCliente::marcarPrincipal()`.
 *
 * ⚠️ `sometimes` en los dos: así se puede cambiar sólo la etiqueta sin que el depto se borre
 * por no venir en el cuerpo. Mandarlo en null sí lo borra, que es lo que la persona pidió.
 */
class EditarDireccionRequest extends PeticionDeLaApp
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'etiqueta' => ['sometimes', 'nullable', 'string', 'max:30'],
            'depto' => ['sometimes', 'nullable', 'string', 'max:10'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'etiqueta' => 'nombre',
            'depto' => 'departamento',
        ];
    }
}
