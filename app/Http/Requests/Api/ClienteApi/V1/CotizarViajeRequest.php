<?php

namespace App\Http\Requests\Api\ClienteApi\V1;

use App\Services\Cotizador;

/**
 * Lo que hace falta para cotizar un viaje: los dos extremos y las dos opciones que mueven el
 * precio.
 */
class CotizarViajeRequest extends PeticionDeLaApi
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->reglasDeUbicacion('origen'),
            ...$this->reglasDeUbicacion('destino'),
            'retorno_origen' => ['nullable', 'boolean'],
            'envia_dinero_monto' => ['nullable', 'numeric', 'min:1', $this->topeDeLaGarantia()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->mensajesDeUbicacion(),
            // ⚠️ Acá el tope hace falta aunque no haya nada que guardar: sin él, la misma
            // entrada con la que el alta daba 500 contestaba 200 con un precio de catorce
            // dígitos. Cotizar lo que después no se puede dar de alta no es una cotización.
            ...$this->mensajeDelTope('envia_dinero_monto', Cotizador::garantiaMaxima()),
        ];
    }
}
