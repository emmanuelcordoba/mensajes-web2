<?php

namespace App\Http\Requests\Panel;

use App\Models\Rol;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Lo que el panel acepta al crear o editar una cuenta.
 *
 * Una sola clase para los dos caminos: las diferencias son dos —la contraseña no se
 * acepta al crear y es opcional al editar, y al editar el email se compara ignorando la
 * propia fila—, y tenerlas juntas es lo que hace que no se separen. En el sistema viejo
 * eran dos `FormRequest` y la regla del rol estaba sólo en el de alta, así que la edición
 * no la tenía: por eso allá el rol directamente no se podía cambiar.
 */
class GuardarUsuarioRequest extends FormRequest
{
    /** La autorización la hace la política, desde el controlador. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * ⚠️ El email se normaliza ANTES de validar, no al guardar.
     *
     * El modelo lo baja a minúsculas y lo recorta en su mutador. Si acá se validara
     * «Ana@X.com» tal cual, `unique` no encontraría la fila guardada como «ana@x.com»:
     * pasaría la validación y reventaría contra el índice único al escribir. De ahí
     * salieron los 77 grupos de emails repetidos de producción. Ver DATA-7.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->string('email')->value()))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $editando = $this->route('user') instanceof User ? $this->route('user') : null;

        return [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                // ⚠️ Sin `withoutTrashed()`: una cuenta dada de baja SIGUE ocupando su
                // email, porque `users.email` es UNIQUE a secas. Es la mitad de DATA-7
                // que no era obvia.
                Rule::unique('users', 'email')->ignore($editando?->id),
            ],

            /*
            | ⚠️ **Al crear, la contraseña está PROHIBIDA, no ausente.** Una cuenta del
            | panel nace sin contraseña, y la elige quien la va a usar desde el enlace que
            | le llega por correo: ver `App\Support\InvitacionDeCuenta`.
            |
            | `prohibited` y no simplemente sacar la regla, porque el guardado escribe la
            | contraseña si viene. Sin esta línea, agregar `password` al cuerpo del POST
            | alcanzaría para elegirle la contraseña a otra persona desde afuera del
            | formulario. Es la misma forma de SEC-4: una regla que no está no es una regla
            | que prohíbe.
            |
            | Al editar sigue siendo opcional, porque hace falta para cuando alguien perdió
            | el acceso y no puede recibir el correo. En blanco significa «no la toques»:
            | sin eso, un cambio de nombre le borraría la contraseña a la persona.
            */
            'password' => $editando === null
                ? ['prohibited']
                : ['nullable', 'string', Password::default(), 'confirmed'],

            'rol_id' => [
                'required',
                Rule::exists('roles', 'id')->where(
                    fn ($consulta) => $consulta->whereIn('rol', Rol::DEL_PANEL),
                ),
                // ⚠️ Sólo un administrador crea o nombra a otro administrador. Ver SEC-4:
                // hasta que el panel se separó, una cuenta de comercio llegaba a esta
                // pantalla y podía crearse un administrador.
                function (string $atributo, mixed $valor, callable $falla): void {
                    $esAdmin = Rol::query()->whereKey($valor)->value('rol') === Rol::ADMIN;

                    if ($esAdmin && ! $this->user()?->tieneRol(Rol::ADMIN)) {
                        $falla('Sólo un administrador puede nombrar a otro administrador.');
                    }
                },
            ],

            /*
            | El cliente al que queda atada la cuenta. Significa algo para dos roles y nada
            | para el resto, donde la columna queda en null.
            |
            | - `restringido`: qué pedidos ve ese comercio en el panel (PANEL-3).
            | - `cliente_api`: a quién se le facturan los pedidos que el tercero carga por la
            |   API (API 5/7). ⚠️ **Y por eso también es obligatorio ahí**: una integración sin
            |   cliente carga pedidos que no salen en ningún reporte y no tienen a quién
            |   imputarse, que es justo lo que esto viene a arreglar.
            */
            'cliente_asignado_id' => [
                Rule::requiredIf(fn (): bool => $this->necesitaClienteAsignado()),
                'nullable',
                Rule::exists('clientes', 'id')->whereNull('deleted_at'),
            ],

            'iniciales' => ['nullable', 'string', 'max:2'],
            'color' => ['nullable', 'string', 'max:9'],
        ];
    }

    /** Si el rol elegido es el de un comercio. */
    public function esComercio(): bool
    {
        return $this->rolElegido() === Rol::RESTRINGIDO;
    }

    /** Si el rol elegido es el de una integración de terceros. */
    public function esIntegracion(): bool
    {
        return $this->rolElegido() === Rol::CLIENTE_API;
    }

    /**
     * Si el rol elegido exige tener un cliente atado.
     *
     * ⚠️ La lista vive en `Rol::NECESITAN_CLIENTE` y no acá: la misma pregunta la hacen
     * el validador, el formulario de /admin y el de /panel, y cuando cada uno tenía su
     * copia, la de /panel se quedó corta y el alta de una integración no guardaba nada en
     * silencio. Ver el docblock de la constante.
     */
    public function necesitaClienteAsignado(): bool
    {
        return in_array($this->rolElegido(), Rol::NECESITAN_CLIENTE, true);
    }

    protected function rolElegido(): ?string
    {
        $rol = Rol::query()->whereKey($this->input('rol_id'))->value('rol');

        return is_string($rol) ? $rol : null;
    }

    /**
     * Sólo el campo cuyo nombre no es el de todo el sistema.
     *
     * `name`, `email`, `password` y `rol_id` salen de `lang/es/validation.php`, que es
     * donde viven los nombres por omisión: repetirlos acá es una copia que puede quedar
     * distinta de la otra.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            // ⚠️ «El cliente» y no «el comercio»: para una cuenta `restringido` es su
            // comercio, pero para una integración es el cliente al que se le factura, y el
            // mensaje de error lo lee la misma persona en las dos pantallas. Por eso acá
            // tapa a `cliente_asignado_id` del archivo global, que dice «el cliente
            // asignado».
            'cliente_asignado_id' => 'el cliente',
        ];
    }
}
