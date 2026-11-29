<?php

namespace App\Models;

use App\Support\Direccion;
use App\Support\Ubicacion;
use Database\Factories\DireccionClienteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Una dirección que el cliente se guardó para no volver a tipearla.
 *
 * ⚠️ **Acá sólo hay direcciones verificadas.** `localidad`, `lat`, `lon` y `place_id` son NOT
 * NULL en la tabla: una dirección sin coordenadas no sirve para cotizar ni rutear, y la app no
 * tendría cómo distinguirla de una buena. Por eso la migración no hace backfill de
 * `clientes.direccion` —ver su docblock— y por eso no existe un estado «a confirmar».
 *
 * ⚠️ **`clientes.direccion` sigue siendo la del panel.** Esta tabla no la reemplaza: la
 * columna es `required` y el panel la busca y la edita. Mantener la principal y esa columna
 * diciendo lo mismo es trabajo de la API que escribe, no del modelo.
 *
 * ## La principal
 *
 * Es la que la app ofrece primero y la que el panel ve. Una sola por cliente, garantizado por
 * `direcciones_una_principal_por_cliente`, un índice único parcial: una dirección borrada no
 * bloquea a la siguiente. Cambiarla es bajar una y subir otra en la misma transacción, no un
 * `update` suelto que puede dejar dos.
 *
 * @property int $id
 * @property int $cliente_id
 * @property string|null $etiqueta
 * @property string $calle_altura
 * @property string|null $depto
 * @property string $localidad
 * @property string $provincia
 * @property float $lat
 * @property float $lon
 * @property string $place_id
 * @property bool $principal
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read Cliente $cliente
 */
#[Fillable([
    'etiqueta',
    'calle_altura',
    'depto',
    'localidad',
    'provincia',
    'lat',
    'lon',
    'place_id',
    'principal',
])]
class DireccionCliente extends Model
{
    /** @use HasFactory<DireccionClienteFactory> */
    use HasFactory, SoftDeletes;

    /**
     * Cuántas puede guardar un cliente.
     *
     * ⚠️ **Esto no lo hace cumplir la base**, y está decidido así: un CHECK no cuenta filas y
     * un trigger que las cuente deja pasar dos inserciones concurrentes. Lo hace cumplir la
     * API, que es también donde se le puede contestar al cliente qué pasó.
     *
     * Diez es un punto de partida, no un límite técnico: alcanza para los casos reales
     * —local, depósito, los clientes habituales— y se sube cuando sepamos cómo se usa.
     */
    public const MAXIMO_POR_CLIENTE = 10;

    protected $table = 'direcciones_clientes';

    /**
     * ⚠️ El `default(false)` de la columna lo escribe PostgreSQL al insertar, y Eloquent no lo
     * vuelve a leer: sin esto, una dirección recién creada sin pasar `principal` tiene el
     * atributo en **null** y no en false. Un `if ($direccion->principal)` se porta igual, pero
     * un `=== false` o un `toBeFalse()` no, y una respuesta de la API saldría con `null` donde
     * el contrato dice booleano.
     *
     * Va como default del modelo y no en el trait `LeeLoQueEscribeLaBase`, que es para los
     * valores que la base CALCULA —una secuencia, una columna generada— y hay que ir a
     * buscarlos. Éste se sabe de antemano, así que el modelo nuevo ya puede tenerlo bien.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'principal' => false,
    ];

    /**
     * `cliente_id` no es asignable en masa a propósito: una dirección se crea desde su
     * cliente —`$cliente->direcciones()->create(...)`— y así no hay forma de que un cuerpo de
     * petición la cuelgue de otro.
     *
     * @return BelongsTo<Cliente, $this>
     */
    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    /**
     * Cómo se escribe en una línea: «San Luis 312 3B, San Miguel de Tucumán».
     *
     * El mismo formato que guarda el pedido, porque sale de la misma función. Es lo que se
     * copia a `clientes.direccion` cuando ésta es la principal, y lo que el panel termina
     * leyendo.
     */
    public function comoTexto(): string
    {
        return Direccion::armar($this->calle_altura, $this->depto, $this->localidad);
    }

    /**
     * Si sigue estando dentro del área de cobertura.
     *
     * ⚠️ **Se pregunta al leer y no sólo al guardar.** La cobertura es configuración
     * (`config/cobertura.php`) y puede cambiar después de que el cliente guardó la dirección:
     * una guardada hace seis meses puede haber quedado afuera sin que nadie la toque. La app
     * la muestra deshabilitada y con el motivo, que es mejor que esconderla.
     *
     * El criterio no se reescribe acá: se arma una `Ubicacion` y se le pregunta, que es la que
     * ya sabe que son las dos condiciones —provincia exacta Y localidad en la lista— y que ya
     * compara normalizado, sin acentos ni mayúsculas. Dos copias de la regla de cobertura es
     * exactamente el problema que estamos resolviendo entre el servidor y la app.
     */
    public function estaEnCobertura(): bool
    {
        return $this->comoUbicacion()->estaEnCobertura();
    }

    /**
     * Esta dirección como el punto resuelto que entiende el resto del sistema: es lo que
     * espera `Ubicacion::comoParametro()` para rutear, y lo que ya consume la API de
     * integración.
     */
    public function comoUbicacion(): Ubicacion
    {
        $ubicacion = new Ubicacion;

        $ubicacion->lat = $this->lat;
        $ubicacion->lng = $this->lon;
        $ubicacion->provincia = $this->provincia;
        $ubicacion->localidad = $this->localidad;
        $ubicacion->direccionFormateada = $this->comoTexto();
        $ubicacion->placeId = $this->place_id;

        return $ubicacion;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'lat' => 'float',
            'lon' => 'float',
            'principal' => 'boolean',
        ];
    }
}
