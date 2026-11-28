<?php

namespace App\Http\Requests\Api\ClienteApi\V1;

use App\Models\Pedido;
use App\Services\Cotizador;
use App\Support\Paquete;
use Illuminate\Validation\Rule;

/**
 * Lo que hace falta para dar de alta un pedido por la API.
 *
 * ⚠️ **`costo` no está, y si viene se ignora.** El precio lo calcula el servidor con el mismo
 * cálculo que el endpoint de cotización: un consumidor no puede fijar lo que paga. Es la
 * diferencia con el alta de la app de clientes, que sí acepta el `costo` del teléfono y lo
 * guarda sin contrastarlo (COT-1).
 *
 * ⚠️ `origen` y `destino` son PERSONAS, no direcciones: de quién sale el envío y quién lo
 * recibe. Las direcciones son `direccion_origen` y `direccion_destino`. El pedido las guarda
 * en dos columnas con nombres heredados —`nombre_cliente` y `responsable`— que no dicen eso.
 */
class CrearPedidoPorApiRequest extends PeticionDeLaApi
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            ...$this->reglasDeUbicacion('origen'),
            ...$this->reglasDeUbicacion('destino'),
            'origen' => ['required', 'string', 'max:255'],
            'destino' => ['required', 'string', 'max:255'],
            'destino_telefono' => ['nullable', 'string', 'max:20'],
            'aclaracion_adicional' => ['nullable', 'string', 'max:1000'],
            'gastronomia' => ['nullable', 'boolean'],
            'retorno_origen' => ['nullable', 'boolean'],
            'envia_dinero_monto' => ['nullable', 'numeric', 'min:1', $this->topeDeLaGarantia()],

            /*
            | Qué va en el paquete, que hasta ahora se tiraba en silencio.
            |
            | ⚠️ **Se mandaban y el alta contestaba 200 con los tres en null.** No se
            | validaban ni se rechazaban: se descartaban. O sea que un pedido de la API
            | llegaba al cadete **sin decir qué iba a llevar ni cuánto pesaba**, y el
            | consumidor creía que lo había mandado.
            |
            | ⚠️ **Lista cerrada y no texto libre**, al revés que en el alta de la app. La app
            | manda lo que la persona eligió de dos grupos de radios; un consumidor externo
            | escribe lo que quiere, y un «paquetito» en la columna es un valor que el panel y
            | el teléfono del cadete no saben mostrar. Ver `Support\Paquete`.
            */
            'tipo_paquete' => ['nullable', Rule::in(Paquete::TIPOS)],
            'peso_paquete' => ['nullable', Rule::in(Paquete::PESOS)],

            // El mismo techo que la garantía, por la misma razón: es `numeric(12,2)`. Acá va
            // el de la columna y no el de la tarifa, porque el valor declarado sólo se
            // guarda — no mueve el precio. Ver API 2/7.
            'valor_declarado' => ['nullable', 'numeric', 'min:1', $this->topeDelMonto()],

            /*
            | La referencia con la que el consumidor nombra a su propio pedido, y que hace que
            | un reintento no duplique. Ver `Pedido::LARGO_DE_REFERENCIA_EXTERNA` y el
            | controlador.
            |
            | ⚠️ **Opcional**, así que un alta sin ella sigue funcionando igual que antes: la
            | integración más simple es un POST y nada más. Quien quiera la protección la pide
            | mandándola.
            |
            | ⚠️ **Una referencia en blanco cuenta como no haberla mandado, y no es una
            | decisión de acá.** `TrimStrings` convierte `"   "` en `""` y
            | `ConvertEmptyStringsToNull` lo convierte en null antes de que esta validación
            | vea nada: los dos son middleware global de la aplicación. O sea que el alta la
            | trata como ausente, crea el pedido y contesta 200. **Conviene saberlo al
            | documentar**: un consumidor que mande la referencia en blanco no está protegido
            | contra duplicados y no se va a enterar por la respuesta. Se intentó exceptuar el
            | campo del recorte para poder contestar 422; se descartó porque `TrimStrings`
            | guarda esa lista en estado estático que el framework vacía entre pruebas, así
            | que la garantía no se podía fijar.
            |
            | El `regex` queda igual: es el `CHECK` de la columna dicho acá, y cubre cualquier
            | camino que no pase por ese middleware.
            */
            'referencia_externa' => [
                'nullable',
                'string',
                'max:'.Pedido::LARGO_DE_REFERENCIA_EXTERNA,
                'regex:/\S/',
            ],
        ];
    }

    /**
     * ⚠️ **La referencia se recorta y se acepta como número.**
     *
     * Las dos cosas son correctitud y no comodidad. Un tercero que numera sus pedidos de a uno
     * manda `"referencia_externa": 1` sin comillas, que es un entero en JSON y la regla
     * `string` rechazaría; y `" A-1"` con un espacio de más tiene que ser **la misma**
     * referencia que `"A-1"`, porque si no, el reintento que trae el espacio no se reconoce y
     * duplica: justo el caso que esto viene a evitar.
     *
     * ⚠️ **En la práctica el recorte acá es para los NÚMEROS y para nada más**, porque
     * `TrimStrings` ya recortó todo lo que era una cadena. Queda igual porque es donde se
     * dice, y porque un valor que llegue por otro camino —una llamada interna, una prueba—
     * tiene que normalizarse igual: de esto depende que `" A-1"` sea la misma referencia que
     * `"A-1"`, y por lo tanto que el reintento se reconozca.
     *
     * Si al recortar queda vacío se deja como vino, para que lo rechace `regex:/\S/` en lugar
     * de que una cadena vacía se cuele hasta el `CHECK` de la columna y conteste 500: para el
     * validador, una cadena vacía con `nullable` es «no vino» y las reglas que no son
     * implícitas no se ejecutan. Ver `rules()`.
     */
    protected function prepareForValidation(): void
    {
        $referencia = $this->input('referencia_externa');

        if (! is_string($referencia) && ! is_int($referencia) && ! is_float($referencia)) {
            return;
        }

        $recortada = trim((string) $referencia);

        $this->merge([
            'referencia_externa' => $recortada === '' ? $referencia : $recortada,
        ]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->mensajesDeUbicacion(),
            'origen.required' => 'El campo origen es obligatorio: es de quién sale el envío.',
            'destino.required' => 'El campo destino es obligatorio: es quién recibe el envío.',
            ...$this->mensajeDelTope('envia_dinero_monto', Cotizador::garantiaMaxima()),
            'referencia_externa.regex' => 'La referencia externa no puede venir en blanco: '
                .'mandá un valor o no mandes el campo.',
            'referencia_externa.max' => 'La referencia externa no puede pasar de '
                .Pedido::LARGO_DE_REFERENCIA_EXTERNA.' caracteres.',

            // ⚠️ El mensaje dice la lista entera. El `in` de Laravel dice sólo que el valor es
            // inválido, y de un endpoint externo se espera que el error diga cuáles se
            // aceptan: es el mismo criterio que los mensajes de las localidades.
            'tipo_paquete.in' => 'El tipo de paquete tiene que ser uno de: '
                .Paquete::tiposComoTexto().'.',
            'peso_paquete.in' => 'El peso del paquete tiene que ser uno de: '
                .Paquete::pesosComoTexto().'.',
            ...$this->mensajeDelTope('valor_declarado'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'destino_telefono' => 'teléfono de destino',
            'aclaracion_adicional' => 'aclaración adicional',
        ];
    }
}
