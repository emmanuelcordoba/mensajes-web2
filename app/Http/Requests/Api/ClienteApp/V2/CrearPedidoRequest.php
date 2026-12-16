<?php

namespace App\Http\Requests\Api\ClienteApp\V2;

use App\Http\Requests\Api\ClienteApp\V1\PeticionDeLaApp;
use App\Services\Cotizador;

/**
 * El pedido que el cliente carga desde la app.
 *
 * ⚠️ **Las reglas del depto apuntaban a campos que nadie manda.** El sistema viejo valida
 * `direccion_origen_detalle` y `direccion_destino_detalle`, y la app manda
 * `direccion_origen_depto` y `direccion_destino_depto`, que son los que el código después
 * lee para armar la dirección. O sea que el depto entraba sin control de tipo ni de largo.
 * Allá quedó anotado como «TODO: Fixear en una V3»; acá las reglas apuntan a los campos que
 * existen.
 *
 * ⚠️ **`costo` lo manda el cliente y el servidor lo cree.** Es el precio que él mismo
 * cotizó, dando la vuelta por el teléfono. El porqué de que no se pueda cerrar desde acá
 * está en `PedidoDelClienteApp::crear()`.
 *
 * ## El punto de cada extremo: opcional, y no se verifica
 *
 * `place_id`, `lat` y `lon` por extremo son **opcionales**, y van a seguir siéndolo: la app
 * publicada no los manda —hoy los calcula, los usa para cotizar y los tira— y un pedido sin
 * ellos tiene que seguir entrando.
 *
 * Lo que no se acepta es la mitad inútil: **un `place_id` sin coordenadas**, que no se puede ni
 * ubicar en un mapa. Al revés sí vale, y es importante que valga: un par de coordenadas solo ya
 * es un punto al que se puede ir. La misma asimetría está en `ParadaPedido::ponerElPunto()`.
 *
 * ⚠️ **Y no se verifican contra Google, al revés que en las direcciones guardadas.** Es
 * deliberado y conviene entender la diferencia. En `DireccionesDelCliente::guardar()` el
 * `place_id` se resuelve en el servidor porque de ahí sale la decisión de cobertura; acá no se
 * decide nada con esto: el precio ya viene del cliente (COT-1) y estas columnas son el recuerdo
 * de dónde fue el pedido. Verificarlas costaría dos llamadas a Google en el camino de cada alta
 * —el camino caliente— para cuidar un dato cuyo único efecto, si viniera mal, es que la lista
 * de direcciones recientes de ese mismo cliente le muestre algo equivocado a él.
 */
class CrearPedidoRequest extends PeticionDeLaApp
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'direccion_origen_calle_altura' => ['required', 'string', 'max:40'],
            'direccion_origen_depto' => ['nullable', 'string', 'max:50'],
            'direccion_origen_localidad' => ['required', 'string', 'max:30'],

            'direccion_destino_calle_altura' => ['required', 'string', 'max:40'],
            'direccion_destino_depto' => ['nullable', 'string', 'max:50'],
            'direccion_destino_localidad' => ['required', 'string', 'max:30'],

            ...self::elPunto('origen'),
            ...self::elPunto('destino'),

            // ⚠️ El `costo` lo manda el teléfono y el servidor se lo cree (COT-1), así que el
            // tope de la columna es lo único que hay entre un número de catorce dígitos y el
            // insert. En la API el costo no se recibe y este riesgo no existe.
            'costo' => ['required', 'numeric', 'min:0', $this->topeDelMonto()],
            'tipo_paquete' => ['required', 'string', 'max:255'],
            'peso_paquete' => ['required', 'string', 'max:255'],
            'retorno_origen' => ['required', 'boolean'],

            // ⚠️ **Las dos mueven el precio**: se cubren con la misma garantía, que el
            // cotizador cobra por cada mil. Los topes son distintos igual, porque la garantía
            // que el cadete lleva en mano tiene su propio límite: ver `Cotizador::garantiaMaxima()`.
            'envia_dinero_monto' => ['nullable', 'numeric', 'min:1', $this->topeDeLaGarantia()],
            'valor_declarado' => ['nullable', 'numeric', 'min:1', $this->topeDelMonto()],

            // ⚠️ **`max:20`, que es lo que entra en la columna.** Decía 255: un teléfono de 30
            // caracteres pasaba la validación y moría en el insert. La app corta en 20, así que
            // nunca llegó a pasar desde ahí.
            'telefono' => ['required', 'string', 'max:20'],

            // Quién recibe el pedido. La columna se llama `responsable` por herencia y ya la
            // llenan el panel y la API; la app del cliente era la única que no preguntaba,
            // así que el cadete llegaba a una dirección y preguntaba por nadie.
            'responsable' => ['nullable', 'string', 'max:255'],

            'detalle' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Las reglas del punto de un extremo.
     *
     * Las dos coordenadas se exigen entre sí: una latitud sin longitud no es nada. Y el
     * `place_id` exige las coordenadas, **pero no al revés**: un par de coordenadas solo ya es
     * un punto al que se puede ir y por el que se puede rutear, mientras que un `place_id` sin
     * coordenadas no se puede ni ubicar en un mapa. La misma asimetría está en
     * `ParadaPedido::ponerElPunto()`, que es donde se escribe.
     *
     * Los nombres siguen el prefijo que ya usa la app para los otros campos del extremo
     * —`direccion_origen_...`—, así que el cuerpo del alta no cambia de forma: se le agregan
     * tres campos a cada lado.
     *
     * @return array<string, mixed>
     */
    protected static function elPunto(string $extremo): array
    {
        $campo = 'direccion_'.$extremo.'_';

        return [
            $campo.'place_id' => ['nullable', 'string', 'max:255'],

            // Las coordenadas se exigen entre sí, y además las exige el `place_id`: la regla
            // va acá y no allá porque «si viene X tiene que venir Y» se escribe sobre Y.
            $campo.'lat' => [
                'nullable',
                'numeric',
                'between:-90,90',
                'required_with:'.$campo.'lon,'.$campo.'place_id',
            ],
            $campo.'lon' => [
                'nullable',
                'numeric',
                'between:-180,180',
                'required_with:'.$campo.'lat,'.$campo.'place_id',
            ],
        ];
    }

    /**
     * Los mensajes de los topes, que son los únicos que esta petición escribe.
     *
     * ⚠️ El resto cae en los textos de Laravel a propósito —`lang/es/validation.php` está
     * incompleto desde el corte—, pero estos tres tienen que decir la cifra: un «el monto es
     * demasiado grande» sin el número deja a la persona probando a ver dónde está el límite.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...$this->mensajeDelTope('costo'),
            ...$this->mensajeDelTope('valor_declarado'),
            ...$this->mensajeDelTope('envia_dinero_monto', Cotizador::garantiaMaxima()),
        ];
    }

    /**
     * Los mismos textos del sistema viejo: nombran los campos como los ve la persona, con la
     * (A) del origen y la (B) del destino que la pantalla usa.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'direccion_origen_calle_altura' => 'calle y altura (A)',
            'direccion_origen_depto' => 'departamento (A)',
            'direccion_origen_localidad' => 'localidad (A)',
            'direccion_destino_calle_altura' => 'calle y altura (B)',
            'direccion_destino_depto' => 'departamento (B)',
            'direccion_destino_localidad' => 'localidad (B)',
            'telefono' => 'teléfono',
            'responsable' => 'quién recibe',
        ];
    }
}
