<?php

namespace App\Http\Requests\Panel;

use App\Concerns\MontoValidationRules;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Registrar un pago contra el ciclo en curso.
 *
 * ⚠️ Sólo se valida lo que el método usa: el vencimiento y los dos montos que se cobran.
 * El panel viejo validaba además `monto_semanal`, `monto_pagado_efectivo` y
 * `monto_pagado_tickets` —tres campos de sólo lectura que el método ignora—, y eso
 * sugería lo contrario de lo que pasa. Se sacaron al cerrar PANEL-9.
 */
class RegistrarPagoRequest extends FormRequest
{
    use MontoValidationRules;

    /** La autorización la hace la política, desde el controlador. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'fecha_vencimiento' => [
                'required',
                'date',
                'before_or_equal:'.now()->addYear()->toDateString(),
            ],
            // ⚠️ **Tenían el mismo hueco que los montos de los pedidos**: `numeric|min:0` sin
            // `max`, contra `cobranza_saldo_movimientos.monto`, que es `numeric(12,2)`. Un
            // monto de catorce dígitos pasaba la validación y moría en el insert con un 500.
            // Ver `Support\Monto`.
            'monto_efectivo' => ['required', 'numeric', 'min:0', $this->topeDelMonto()],
            'monto_tickets' => ['required', 'numeric', 'min:0', $this->topeDelMonto()],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->mensajeDelTope('monto_efectivo'),
            ...$this->mensajeDelTope('monto_tickets'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'fecha_vencimiento' => 'la fecha de vencimiento',
            'monto_efectivo' => 'el efectivo',
            'monto_tickets' => 'los tickets',
        ];
    }
}
