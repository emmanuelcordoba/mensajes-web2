<?php

namespace App\Models;

use App\Support\Direccion;
use App\Support\Ubicacion;
use Database\Factories\ParadaPedidoFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Un punto del recorrido de un pedido: de dónde sale, a dónde va, o —cuando exista— algo del
 * medio.
 *
 * ⚠️ **El origen y el destino son paradas**, no dos casos aparte. El motivo está en la
 * migración: el día que un pedido tenga cuatro puntos, `Pedido::estado` ya no alcanza para
 * decir por cuál va, y hace falta estado por parada. Los extremos lo necesitan igual que los
 * del medio —el origen se completa cuando retiró, el destino cuando entregó—, así que
 * dejarlos afuera obligaría a duplicar esas columnas en `pedidos`.
 *
 * ⚠️ **Un pedido puede no tener ninguna.** Es el caso normal de esta tabla: los 959.973
 * pedidos que ya existen, los que carga el panel en texto libre y los que manda la app
 * publicada, que calcula el punto para cotizar y no lo manda en el alta. La pregunta «¿tiene
 * un punto?» se le hace al pedido antes de ofrecer «repetirlo» o de mostrarlo entre las
 * direcciones recientes, y la respuesta es muchas veces no.
 *
 * ## Qué es obligatorio acá, y es poco
 *
 * Casi nada, porque los tres caminos que escriben pedidos traen datos distintos: la app de
 * clientes manda la dirección desarmada y el punto sólo si la persona eligió del
 * autocompletado; la API de integración manda localidad y punto pero no `calle_altura`, porque
 * recibe la dirección como un texto libre de 255; y el panel no tiene ninguno de los dos. Lo
 * único que la tabla exige es que la fila diga algo: o la dirección desarmada, o un punto.
 *
 * ⚠️ **`usada_en` no es una columna de esta tabla.** Es el `created_at` del pedido, y existe
 * sólo en las paradas que devuelve `DireccionesRecientes`, que lo trae en la misma consulta
 * para poder ordenar por último uso. En una parada leída de cualquier otra forma es null. Está
 * declarado abajo porque el recurso lo lee, y tiene cast por lo mismo.
 *
 * @property int $id
 * @property int $pedido_id
 * @property int $orden
 * @property string|null $calle_altura
 * @property string|null $depto
 * @property string|null $localidad
 * @property float|null $lat
 * @property float|null $lon
 * @property string|null $place_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $usada_en
 * @property-read Pedido $pedido
 */
#[Fillable([
    'orden',
    'calle_altura',
    'depto',
    'localidad',
    // El punto entra por `ponerElPunto()`, que es donde está la regla de que un `place_id`
    // sin coordenadas no se guarda. Son fillable igual porque la factory asigna en masa.
    'lat',
    'lon',
    'place_id',
])]
class ParadaPedido extends Model
{
    /** @use HasFactory<ParadaPedidoFactory> */
    use HasFactory;

    /**
     * El origen es siempre la parada 1.
     *
     * ⚠️ **No es «la primera que se escribió».** Los dos extremos se registran por separado y
     * uno puede faltar: cuando la API de integración cotiza y Google resuelve el destino pero
     * no el origen, la única fila del pedido es la del destino. Si el orden se asignara por
     * llegada, esa fila quedaría como la parada 1 y el pedido mentiría sobre de dónde salió.
     */
    public const ORDEN_DEL_ORIGEN = 1;

    /**
     * Y el destino, mientras un pedido tenga dos puntos, es la parada 2.
     *
     * Es el `orden` con que se escribe el destino hoy. Para **leerlo** no se usa esta
     * constante sino `Pedido::destino()`, que toma la última: el día que haya paradas
     * intermedias, el destino va a ser la 4 o la 7 y esta constante va a seguir diciendo
     * dónde arranca el final del recorrido de un pedido de dos puntos.
     */
    public const ORDEN_DEL_DESTINO = 2;

    protected $table = 'paradas_pedidos';

    /** @return BelongsTo<Pedido, $this> */
    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    /**
     * Guarda el punto: las coordenadas y, si lo hay, el `place_id`.
     *
     * ⚠️ **Las coordenadas son el mínimo y el `place_id` es un extra, no son un paquete.** Un
     * par de coordenadas solo ya es un punto al que se puede ir y por el que se puede rutear
     * —`Ubicacion::comoParametro()` cae a ellas—, y la API de integración manda justamente eso:
     * cuando el consumidor da coordenadas, `GoogleMaps::geocodificarCoordenadas()` descarta a
     * propósito el `place_id` que Google encontró cerca, porque el consumidor pidió ESE punto y
     * no otro. Exigir los tres juntos tiraría esas coordenadas.
     *
     * Lo que sí se descarta es un **`place_id` sin coordenadas**: es la mitad inútil, no se
     * puede ubicar en un mapa y entraría a la tabla como si sirviera.
     *
     * ⚠️ **Esta regla vive acá y no en cada quien escribe**, que son tres caminos con datos de
     * distinta procedencia: la app de clientes los recibe del teléfono, la API de integración
     * los tiene de haber geocodificado, y el panel no los tiene. Y además está como CHECK en la
     * tabla, para que siga siendo cierta si alguien escribe por otro lado.
     *
     * La localidad, la calle y el depto los escribe quien llama: en la app salen de lo que
     * mandó la persona y en la API de lo que devolvió Google, y esa diferencia importa.
     */
    public function ponerElPunto(?Ubicacion $ubicacion): void
    {
        $hayCoordenadas = $ubicacion !== null && $ubicacion->lat !== null && $ubicacion->lng !== null;

        $this->lat = $hayCoordenadas ? $ubicacion->lat : null;
        $this->lon = $hayCoordenadas ? $ubicacion->lng : null;

        $this->place_id = $hayCoordenadas
            && is_string($ubicacion->placeId)
            && $ubicacion->placeId !== ''
                ? $ubicacion->placeId
                : null;
    }

    /** Si de esta parada quedó un punto y no sólo texto. */
    public function tienePunto(): bool
    {
        return is_float($this->lat) && is_float($this->lon);
    }

    /**
     * La parada como el punto resuelto que entiende el resto del sistema, o null si de ella no
     * quedó más que el texto.
     *
     * El `place_id` puede venir en null y la `Ubicacion` sigue sirviendo: `comoParametro()` cae
     * a las coordenadas. Lo que no se puede hacer con una así es deduplicar por lugar, que es
     * lo que necesita «recientes» de 4/8.
     *
     * ⚠️ **Sirve para rutear y para prellenar, NO para decidir cobertura**, al revés que la de
     * `DireccionCliente::comoUbicacion()`. Dos motivos, y los dos importan: cuando los datos
     * vienen de la app los mandó el teléfono sin que el servidor los verificara —ver
     * `PedidoDelClienteApp::crear()`— y acá no se guarda la provincia, así que a esta ubicación
     * le falta la mitad del criterio de cobertura. No se le pone la de la configuración porque
     * sería afirmar algo que nadie comprobó. Cuando el cliente convierte una dirección reciente
     * en una guardada, la cobertura se decide volviendo a resolver el `place_id` contra Google,
     * que es lo que hace `DireccionesDelCliente::guardar()`.
     */
    public function comoUbicacion(): ?Ubicacion
    {
        if (! $this->tienePunto()) {
            return null;
        }

        $ubicacion = new Ubicacion;

        $ubicacion->lat = $this->lat;
        $ubicacion->lng = $this->lon;
        $ubicacion->localidad = $this->localidad;
        $ubicacion->placeId = $this->place_id;
        $ubicacion->direccionFormateada = $this->comoTexto();

        return $ubicacion;
    }

    /**
     * La parada en una línea, con el mismo formato que `pedidos.direccion`.
     *
     * ⚠️ **Se arma de los campos de la parada, no se copia de `pedidos`.** Para un pedido de la
     * app da exactamente el mismo texto, porque `PedidoDelClienteApp` armó esa columna con
     * estos mismos tres valores y el mismo `Direccion::armar()`. Para uno de la API de
     * integración da null, porque ahí no hay `calle_altura`: el texto completo de ese pedido
     * está en `pedidos.direccion`, que es un texto libre de 255 y no se puede desarmar.
     */
    public function comoTexto(): ?string
    {
        if ($this->calle_altura === null || $this->localidad === null) {
            return null;
        }

        return Direccion::armar($this->calle_altura, $this->depto, $this->localidad);
    }

    /**
     * ⚠️ Las coordenadas van a float: son `double precision` y se usan para medir distancias,
     * no para contar plata. Lo de `Pedido` —que `valor` y `garantia` NO se castean— vale igual
     * y por el mismo motivo al revés.
     *
     * ⚠️ **`usada_en` NO es una columna de esta tabla**: es el `created_at` del pedido, que
     * `DireccionesRecientes` trae en la misma consulta para poder ordenar por último uso y para
     * que la app pueda decir «usada el 12/11». El cast está acá porque sin él llega como texto
     * y el recurso tendría que parsearlo. En una parada leída de cualquier otra forma el
     * atributo no existe, y un cast sobre un atributo ausente no hace nada.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'orden' => 'integer',
            'lat' => 'float',
            'lon' => 'float',
            'usada_en' => 'datetime',
        ];
    }
}
