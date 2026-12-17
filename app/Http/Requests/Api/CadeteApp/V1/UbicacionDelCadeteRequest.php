<?php

namespace App\Http\Requests\Api\CadeteApp\V1;

/**
 * Dónde está el cadete, que la app manda sola mientras está activa.
 *
 * ⚠️ El sistema viejo acepta esto por `form-data` o por JSON, con dos caminos distintos y
 * dos validaciones distintas —una de ellas devolvía 400 en vez de 422—. Un `FormRequest` lee
 * los dos formatos igual.
 *
 * ⚠️ **`simulated` es opcional y tiene que seguir siéndolo.** Lo manda la app desde la
 * versión que lo agregue, y el día del despliegue no lo manda ningún teléfono: exigirlo
 * sería rechazar la posición de todos los cadetes en la calle. Cuando no viene, la columna
 * queda en NULL, que significa «esta versión no lo informa» y no «no es simulada».
 */
class UbicacionDelCadeteRequest extends PeticionDeLaApp
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lon' => ['required', 'numeric', 'between:-180,180'],

            // El nombre es el del plugin —`location.isFromMockProvider()` de Android—, y se
            // deja tal cual para que se pueda seguir de punta a punta.
            'simulated' => ['nullable', 'boolean'],
        ];
    }
}
