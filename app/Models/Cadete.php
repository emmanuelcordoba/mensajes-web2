<?php

namespace App\Models;

use App\Models\Concerns\LeeLoQueEscribeLaBase;
use Database\Factories\CadeteFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Un cadete. Son 1.768 en producción, y la tabla con más restricciones del
 * esquema, porque es la que tenía más datos sucios.
 *
 * ## Lo que el esquema ahora garantiza, y antes no
 *
 * `numero_movil` y `dni` son UNIQUE **incluyendo a los dados de baja** (decidido el
 * 2026-09-12), `dni` es INTEGER, `estado` y `tipo_vehiculo` tienen CHECK, y
 * `modalidad_cobranza` es NOT NULL con DEFAULT 'Semanal'. En el sistema viejo el
 * mismo DNI convivía como `"30111222"` y `30111222` —105 grupos repetidos al
 * castear, DATA-4— y había cadetes sin modalidad.
 *
 * ⚠️ Por eso **`guardarDni()` no existe acá**. En MongoDB había que escribir el DNI
 * con un `update()` directo, porque Eloquent no veía `"30111222"` → `30111222` como
 * un cambio y `save()` no escribía nada (PANEL-15). Sobre una columna INTEGER el
 * problema no puede existir.
 *
 * ⚠️ `fecha_nacimiento` es `DATE NOT NULL` **sin CHECK de rango**, así que la base
 * acepta el año 190. Hay 32 cadetes con fechas imposibles y son 41 personas
 * contando las postulaciones (DATA-10): se corrigen antes de migrar, no acá.
 *
 * ## El cierre de actividad va en el guardado, no en un método
 *
 * `cerrarActividadSiSaleDeLaApp()` se dispara en `saving`, en **cualquier** camino
 * que saque al cadete de la app. Antes lo escribía sólo `cambiarEstado()` y sólo
 * desde `activo-app` —la condición comparaba ese estado dos veces—, así que con un
 * pedido en curso, al cerrar sesión o al sacarlo la central de la cola, el tramo de
 * actividad quedaba abierto para siempre. Ver PANEL-17.
 *
 * @property int $id
 * @property int $numero_movil
 * @property string $apellidos
 * @property string $nombres
 * @property string $direccion
 * @property string $telefono
 * @property Carbon $fecha_nacimiento
 * @property int|null $dni
 * @property string|null $observaciones
 * @property string $estado
 * @property string $tipo_vehiculo
 * @property float|null $ubicacion_lat
 * @property float|null $ubicacion_lon
 * @property Carbon|null $ubicacion_actualizada_en
 * @property bool|null $ubicacion_simulada ⚠️ NULL es «la app no lo informa»; false, «la
 *                                         app dice que la posición es real». No son lo mismo.
 * @property string|null $fcm_token
 * @property string|null $dispositivo_modelo ⚠️ Lo dice el teléfono: no prueba nada.
 * @property string|null $dispositivo_sistema
 * @property string|null $dispositivo_user_agent la cadena cruda, por si el parser se queda mudo
 * @property string|null $version_app NULL es «no manda la cabecera», o sea anterior a la 2.3.14
 * @property Carbon|null $dispositivo_visto_primero_at ⚠️ De ESTE teléfono, no del cadete
 * @property Carbon|null $dispositivo_visto_ultimo_at
 * @property int|null $orden_cola
 * @property Carbon|null $fecha_inicio
 * @property Carbon|null $fecha_vencimiento
 * @property string|null $monto_semanal
 * @property string|null $monto_deuda
 * @property string|null $monto_pagado_efectivo
 * @property string|null $monto_pagado_tickets
 * @property string|null $cobranza_saldo
 * @property bool $tiene_monto_semanal_personal
 * @property string $modalidad_cobranza
 * @property int $user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read string $nombre_completo
 * @property-read User|null $user ⚠️ Puede ser null aunque `cadetes.user_id` sea NOT
 *                NULL: `User` usa SoftDeletes, así que si la cuenta está dada de
 *                baja la relación no la devuelve. Decía `User` a secas y eso hacía
 *                que cualquier `?->` sobre ella pareciera de más.
 * @property-read Collection<int, Pedido> $pedidos
 * @property-read Collection<int, ActividadCadete> $actividades
 * @property-read Collection<int, Mensaje> $mensajes
 * @property-read Collection<int, LogEstadoPedido> $logsEstadosPedidos
 * @property-read Collection<int, MovimientoCobranzaSaldo> $movimientosCobranzaSaldo
 * @property-read Postulacion|null $postulacion
 */
#[Fillable([
    'numero_movil',
    'apellidos',
    'nombres',
    'direccion',
    'telefono',
    'fecha_nacimiento',
    'dni',
    'observaciones',
    'estado',
    'tipo_vehiculo',
    'ubicacion_lat',
    'ubicacion_lon',
    'ubicacion_actualizada_en',
    'ubicacion_simulada',
    'fcm_token',
    'orden_cola',
    'fecha_inicio',
    'fecha_vencimiento',
    'monto_semanal',
    'monto_deuda',
    'monto_pagado_efectivo',
    'monto_pagado_tickets',
    'cobranza_saldo',
    'tiene_monto_semanal_personal',
    'modalidad_cobranza',
    'user_id',
])]
class Cadete extends Model
{
    /** @use HasFactory<CadeteFactory> */
    use HasFactory, LeeLoQueEscribeLaBase, SoftDeletes;

    /**
     * Las dos con `DEFAULT` en la tabla. `modalidad_cobranza` arranca en 'Semanal',
     * que es lo que a producción le falta, y el booleano en `false`. Ver el trait.
     *
     * @return list<string>
     */
    protected function loQueEscribeLaBase(): array
    {
        return ['tiene_monto_semanal_personal', 'modalidad_cobranza'];
    }

    public const ESTADO_ACTIVO_APP = 'activo-app';

    public const ESTADO_ACTIVO_WEB = 'activo-web';

    public const ESTADO_INACTIVO = 'inactivo';

    public const ESTADO_CON_PEDIDO_APP = 'con-pedido-app';

    public const ESTADO_POSTULADO = 'postulado';

    /** Los cinco, en el orden del CHECK de la columna. */
    public const ESTADOS = [
        self::ESTADO_ACTIVO_APP,
        self::ESTADO_ACTIVO_WEB,
        self::ESTADO_INACTIVO,
        self::ESTADO_CON_PEDIDO_APP,
        self::ESTADO_POSTULADO,
    ];

    /** Los estados en que el cadete está trabajando desde la app. */
    public const ESTADOS_EN_LA_APP = [
        self::ESTADO_ACTIVO_APP,
        self::ESTADO_CON_PEDIDO_APP,
    ];

    /** Los estados en que está en la cola y puede recibir un pedido. */
    public const ESTADOS_ACTIVOS = [
        self::ESTADO_ACTIVO_APP,
        self::ESTADO_ACTIVO_WEB,
    ];

    /**
     * Cómo el panel nombra cada estado.
     *
     * ⚠️ Los cinco, y el listado viejo nombraba tres: `con-pedido-app` y `postulado` caían
     * en el `@default` del switch y se mostraban crudos, con el guión y todo.
     */
    public const ETIQUETAS_DE_ESTADO = [
        self::ESTADO_ACTIVO_APP => 'Activo App',
        self::ESTADO_ACTIVO_WEB => 'Activo Web',
        self::ESTADO_INACTIVO => 'Inactivo',
        self::ESTADO_CON_PEDIDO_APP => 'Con pedido',
        self::ESTADO_POSTULADO => 'Postulado',
    ];

    public const COBRANZA_SEMANAL = 'Semanal';

    public const COBRANZA_SALDO = 'Saldo';

    public const VEHICULO_BICICLETA = 'B';

    public const VEHICULO_MOTOCICLETA = 'M';

    /** Sólo hay dos, confirmado contra los 1.689 documentos del origen. */
    public const VEHICULOS = [
        self::VEHICULO_BICICLETA => 'Bicicleta',
        self::VEHICULO_MOTOCICLETA => 'Motocicleta',
    ];

    /**
     * Los mismos dos, en una letra, para una columna angosta.
     *
     * ⚠️ **Es la letra y no «Bici»/«Moto», y la vuelta atrás fue deliberada.** Existe por la
     * columna «Cadetes activos» de Inicio, que tiene dos doceavos de ancho. Medido el
     * 2026-11-09: la tabla de esa columna necesita 204 px y a 1366 de pantalla la tarjeta le
     * da 161 y la recorta con `overflow-hidden`, **sin barra para desplazarse**. O sea que
     * los últimos botones de la fila no quedaban escondidos: no se dibujaban, y nadie en el
     * mostrador podía llegar a ellos.
     *
     * Esto nació como «Bici»/«Moto» para no obligar a saberse la letra de memoria, que es lo
     * que pasaba en el panel viejo —imprimía `tipo_vehiculo` crudo—. El argumento no se
     * sostuvo: las personas que usan esta pantalla vienen de años de ese panel y leen M y B
     * sin pensarlo. El nombre entero sigue estando en el `title` y en `aria-label`.
     *
     * ⚠️ Hoy el valor coincide con lo que guarda la columna, y aun así el mapa se escribe:
     * lo que la pantalla muestra no tiene por qué seguir a lo que la base codifica, y el día
     * que esos códigos cambien esto no debería cambiar con ellos.
     */
    public const VEHICULOS_CORTOS = [
        self::VEHICULO_BICICLETA => 'B',
        self::VEHICULO_MOTOCICLETA => 'M',
    ];

    /**
     * ⚠️ Los montos —`monto_semanal`, `monto_deuda`, `cobranza_saldo` y los dos
     * pagados— NO se castean. Son `NUMERIC(12,2)` y llegan como string: castearlos
     * a `float` es donde se pierden los centavos de una deuda.
     *
     * `orden_cola` es un timestamp Unix en segundos, no una posición. Es BIGINT
     * porque un INTEGER desborda en enero de 2038.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'fecha_nacimiento' => 'date',
            'fecha_inicio' => 'date',
            'fecha_vencimiento' => 'date',
            'ubicacion_lat' => 'float',
            'ubicacion_lon' => 'float',
            'ubicacion_actualizada_en' => 'datetime',
            'orden_cola' => 'integer',
            'tiene_monto_semanal_personal' => 'boolean',
            'ubicacion_simulada' => 'boolean',
            'dispositivo_visto_primero_at' => 'datetime',
            'dispositivo_visto_ultimo_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // El fin de la actividad se registra al guardar, en cualquier camino que
        // saque al cadete de la app. Ver PANEL-17 y el docblock de arriba.
        static::saving(static function (self $cadete): void {
            $cadete->cerrarActividadSiSaleDeLaApp();
        });
    }

    /**
     * Cierra el tramo de actividad abierto, si el estado que se va a guardar saca
     * al cadete de la app.
     *
     * ⚠️ Cierra **el abierto**, no el último creado. El sistema viejo buscaba el
     * último por fecha sin filtrar por `fin`, así que podía volver a cerrar uno ya
     * cerrado y dejar el abierto de verdad sin tocar.
     */
    public function cerrarActividadSiSaleDeLaApp(): void
    {
        if (! $this->exists || ! $this->isDirty('estado')) {
            return;
        }

        $estaba = in_array($this->getOriginal('estado'), self::ESTADOS_EN_LA_APP, true);

        if (! $estaba || $this->estaEnLaApp()) {
            return;
        }

        $this->actividades()->abiertas()->first()?->cerrar();
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<Pedido, $this> */
    public function pedidos(): HasMany
    {
        return $this->hasMany(Pedido::class);
    }

    /** @return HasMany<ActividadCadete, $this> */
    public function actividades(): HasMany
    {
        return $this->hasMany(ActividadCadete::class);
    }

    /** @return HasMany<Mensaje, $this> */
    public function mensajes(): HasMany
    {
        return $this->hasMany(Mensaje::class);
    }

    /** @return HasMany<LogEstadoPedido, $this> */
    public function logsEstadosPedidos(): HasMany
    {
        return $this->hasMany(LogEstadoPedido::class);
    }

    /** @return HasMany<MovimientoCobranzaSaldo, $this> */
    public function movimientosCobranzaSaldo(): HasMany
    {
        return $this->hasMany(MovimientoCobranzaSaldo::class);
    }

    /**
     * La postulación de la que salió, si vino de una.
     *
     * @return HasOne<Postulacion, $this>
     */
    public function postulacion(): HasOne
    {
        return $this->hasOne(Postulacion::class);
    }

    /**
     * Apellidos primero, que es como lo muestra el panel.
     *
     * @return Attribute<string, never>
     */
    protected function nombreCompleto(): Attribute
    {
        return Attribute::make(
            get: fn (): string => trim("{$this->apellidos} {$this->nombres}"),
        );
    }

    public function estaEnLaApp(): bool
    {
        return in_array($this->estado, self::ESTADOS_EN_LA_APP, true);
    }

    public function estaActivo(): bool
    {
        return in_array($this->estado, self::ESTADOS_ACTIVOS, true);
    }

    /**
     * Si está trabajando: en la cola, o con un pedido en la mano.
     *
     * Es la condición con la que la central decide si el botón saca de la cola o pone en
     * ella, y la misma que usa `alternarEstadoDesdeLaCentral()`. Los dos únicos estados que
     * quedan afuera son `inactivo` y `postulado`.
     */
    public function estaTrabajando(): bool
    {
        return $this->estaActivo() || $this->estado === self::ESTADO_CON_PEDIDO_APP;
    }

    /**
     * Lo pone en la cola de la web, o lo saca.
     *
     * Es el `cambiarEstado('web')` del panel viejo. **No guarda**: el que llama decide
     * cuándo, y el cierre del tramo de actividad se dispara en el `saving` del modelo.
     *
     * ⚠️ Activar desde la web NO abre un tramo de actividad, y es lo que hacía el sistema
     * viejo: el tramo lo abría sólo la app. O sea que las horas que un cadete trabaja
     * puesto en la cola por la central no están en ningún informe de actividad. Se deja
     * igual porque cambiarlo es cambiar qué miden esos informes, y eso no es una decisión
     * de esta pantalla.
     *
     * ⚠️ Saca de la cola también a un cadete con un pedido en curso —`con-pedido-app`—,
     * como hacía el panel viejo: es la forma que tiene la central de bajar a alguien que
     * dejó el pedido colgado.
     */
    public function alternarEstadoDesdeLaCentral(): void
    {
        if ($this->estaTrabajando()) {
            $this->estado = self::ESTADO_INACTIVO;

            return;
        }

        $this->estado = self::ESTADO_ACTIVO_WEB;
        // Es un timestamp Unix y no una posición: el orden de la cola es el de llegada.
        $this->orden_cola = now()->getTimestamp();
    }

    /**
     * Lo pone en la cola desde la app, o lo saca.
     *
     * Es el `cambiarEstado('app')` del sistema viejo, y es el gemelo de
     * `alternarEstadoDesdeLaCentral()`. **No guarda**: el que llama decide cuándo.
     *
     * ⚠️ **Acá sí se abre un tramo de actividad, y en la central no.** Es la diferencia
     * entre los dos caminos y no es un olvido: los informes de horas trabajadas miden la
     * app. Un cadete puesto en la cola desde el mostrador no manda ubicación ni abre tramo.
     *
     * ⚠️ El cierre del tramo no se escribe acá: lo dispara el `saving` del modelo por
     * cualquier camino que lo saque de la app. Ver PANEL-17.
     *
     * @return bool Si quedó activo. Falso cuando lo que hizo fue salir.
     */
    public function alternarEstadoDesdeLaApp(): bool
    {
        if ($this->estaTrabajando()) {
            $this->estado = self::ESTADO_INACTIVO;

            return false;
        }

        $this->estado = self::ESTADO_ACTIVO_APP;
        // Es un timestamp Unix y no una posición: el orden de la cola es el de llegada.
        $this->orden_cola = now()->getTimestamp();

        return true;
    }

    public function cobraPorSaldo(): bool
    {
        return $this->modalidad_cobranza === self::COBRANZA_SALDO;
    }

    /**
     * Si a este cadete le queda algún pedido sin terminar: asignado o en curso.
     *
     * ⚠️ El método viejo consultaba `Auth::user()->cadete`, o sea que preguntaba
     * por el cadete de la sesión y no por `$this`: llamarlo sobre otro cadete
     * respondía por el que estaba conectado. Acá pregunta por sí mismo.
     */
    public function tienePedidoSinTerminar(): bool
    {
        return $this->pedidos()->whereIn('estado', Pedido::ESTADOS_SIN_TERMINAR)->exists();
    }

    /**
     * Los que están trabajando pero fuera de la cola, con pedidos todavía en la mano.
     *
     * Es el grupo de abajo del selector de asignación: a un cadete se le da más de un
     * pedido seguido, y cuando acepta el primero sale de la cola. Sin esto, el único modo
     * de darle el segundo era esperar a que terminara.
     *
     * ⚠️ `whereDoesntHave` no: la pregunta es por el ESTADO del cadete. Alguien que está
     * en la cola con un pedido asignado sin aceptar va en el grupo de arriba, con los que
     * esperan, que es donde la oficina lo busca.
     *
     * @param  Builder<Cadete>  $query
     * @return Builder<Cadete>
     */
    public function scopeConPedidoSinTerminar(Builder $query): Builder
    {
        return $query
            ->whereNotIn('estado', self::ESTADOS_ACTIVOS)
            ->whereHas('pedidos', fn (Builder $p) => $p->whereIn('estado', Pedido::ESTADOS_SIN_TERMINAR));
    }

    /**
     * Su lugar en la cola, empezando en 1, o null si no está en la cola.
     *
     * ⚠️ El método viejo devolvía `false` para el primero de la cola, porque
     * `Collection::search()` devuelve el índice 0 y el código hacía
     * `$posicion ? $posicion+1 : $posicion`. O sea que el cadete que iba primero
     * veía lo mismo que uno que no estaba en la cola.
     */
    public function posicionEnCola(): ?int
    {
        // La columna es nullable, y un cadete activo sin orden_cola no está
        // realmente en la cola: no tiene lugar que informar.
        if (! $this->estaActivo() || $this->orden_cola === null) {
            return null;
        }

        return self::query()->enLaCola()->where('orden_cola', '<=', $this->orden_cola)->count();
    }

    /**
     * Los que están en la cola, en orden de llegada.
     *
     * @param  Builder<Cadete>  $query
     * @return Builder<Cadete>
     */
    public function scopeEnLaCola(Builder $query): Builder
    {
        return $query->whereIn('estado', self::ESTADOS_ACTIVOS)->orderBy('orden_cola');
    }

    /**
     * A quién se le puede dar un pedido: a cualquiera con la cuenta habilitada.
     *
     * No pide que esté activo. Se le puede asignar a alguien que no está en la cola —el
     * panel viejo también dejaba, y la central lo usa: el cadete avisa por teléfono o pasa
     * por el mostrador—; lo que no se puede es darle un pedido a una cuenta bloqueada.
     *
     * ⚠️ Pregunta por el usuario y no por el cadete, y por eso es un `whereHas`: el bloqueo
     * vive en `users.bloqueado`. El selector del panel viejo ofrecía `Cadete::all()`, con
     * los 86 bloqueados adentro.
     *
     * @param  Builder<Cadete>  $query
     * @return Builder<Cadete>
     */
    public function scopeOfrecibles(Builder $query): Builder
    {
        return $query->whereHas('user', fn (Builder $u) => $u->whereNull('bloqueado'));
    }

    /**
     * Sugerencia para el campo «número de móvil» del alta de una postulación.
     *
     * Es una lectura pura: el valor sólo precarga un campo que el administrador
     * reescribe a mano. **No hay secuencia** y no debe haberla —en la práctica se
     * recicla el número del cadete que se va, así que los números vuelven para
     * atrás—. Ver PANEL-5.
     *
     * `withTrashed` porque el número de un cadete dado de baja ya fue emitido, y
     * además es parte del UNIQUE.
     *
     * ⚠️ En el sistema viejo esto traía los 1.768 números y los casteaba en PHP,
     * porque algunos estaban guardados como string y BSON los ordena después de los
     * números. Sobre una columna INTEGER es un `max()` que sale del índice.
     */
    public static function siguienteNumeroMovil(): int
    {
        return (int) self::withTrashed()->max('numero_movil') + 1;
    }

    /**
     * Descuenta del saldo lo que corresponde por un pedido finalizado.
     *
     * No hace nada si el cadete no cobra por saldo. Devuelve el movimiento escrito,
     * o null si no había nada que cobrar.
     *
     * ⚠️ **`pedido_id` se escribe siempre**, y es lo que impide el cobro doble: el
     * índice único parcial `cobranza_mov_un_descuento_por_pedido` deja un solo
     * descuento por pedido. El sistema viejo no guardaba el pedido, y por eso COB-1
     * pudo medir 438 cobros dobles por $233.243,64 sin que nada los frenara.
     *
     * ⚠️ Va en una transacción porque son dos escrituras que no pueden quedar a
     * medias: el movimiento y el saldo nuevo. Si el índice rechaza un segundo cobro,
     * el saldo no se toca.
     */
    public function cobrarSaldoPedido(Pedido $pedido, ?int $userId = null): ?MovimientoCobranzaSaldo
    {
        if (! $this->cobraPorSaldo()) {
            return null;
        }

        return DB::transaction(function () use ($pedido, $userId): MovimientoCobranzaSaldo {
            $monto = $pedido->montoDeCobranzaSaldo();

            $movimiento = $this->movimientosCobranzaSaldo()->create([
                'monto' => $monto,
                'monto_positivo' => false,
                'saldo_parcial' => $this->cobranza_saldo,
                'tipo' => MovimientoCobranzaSaldo::PEDIDO_FINALIZADO,
                'user_id' => $userId,
                'pedido_id' => $pedido->id,
            ]);

            $this->cobranza_saldo = bcsub(Pedido::comoMonto($this->cobranza_saldo), $monto, 2);
            $this->save();

            return $movimiento;
        });
    }

    /**
     * Carga saldo: el movimiento que la oficina escribe cuando el cadete paga.
     *
     * Es el gemelo de `cobrarSaldoPedido()`, y por eso vive al lado: uno suma y el otro
     * resta, los dos escriben un movimiento y el saldo nuevo, y los dos van en una
     * transacción porque son dos escrituras que no pueden quedar a medias.
     *
     * ⚠️ `user_id` SE ESCRIBE SIEMPRE. En el sistema viejo la columna no estaba en el
     * `$fillable` y la asignación masiva la descartaba en silencio: **ninguno de los
     * 12.827 movimientos migrados dice quién lo hizo** (PANEL-13). Es plata que entra por
     * el mostrador; que no quede sin firma es la mitad del punto de registrarla.
     *
     * ⚠️ `saldo_parcial` es el saldo ANTES del movimiento, que es como lo guarda la tabla.
     *
     * ⚠️ `bcadd` y no `+`: la columna es `NUMERIC(12,2)` y llega como string. Sumarla
     * como float es donde se pierden los centavos.
     *
     * @param  numeric-string  $monto
     */
    public function cargarSaldo(string $monto, ?int $userId = null): MovimientoCobranzaSaldo
    {
        return DB::transaction(function () use ($monto, $userId): MovimientoCobranzaSaldo {
            $movimiento = $this->movimientosCobranzaSaldo()->create([
                'monto' => $monto,
                'monto_positivo' => true,
                'saldo_parcial' => $this->cobranza_saldo,
                'tipo' => MovimientoCobranzaSaldo::CARGA_SALDO,
                'user_id' => $userId,
            ]);

            $this->cobranza_saldo = bcadd(Pedido::comoMonto($this->cobranza_saldo), $monto, 2);
            $this->save();

            return $movimiento;
        });
    }

    /**
     * El mínimo, o null si falta alguna de las dos configuraciones con las que se calcula.
     *
     * ⚠️ `saldoMinimo()` lanza en ese caso, y está bien que lo haga donde se cobra. Pero
     * la pantalla de cobranzas tiene que poder abrirse igual y decir qué falta, en vez de
     * responder 500: es además la pantalla desde donde se arregla.
     */
    public static function saldoMinimoSiSePuede(): ?float
    {
        $sePuede = Configuracion::existe('COBRANZA_SALDO_PORCENTAJE')
            && Configuracion::existe('COSTO_MINIMO');

        return $sePuede ? self::saldoMinimo() : null;
    }

    /**
     * El saldo mínimo con que un cadete puede seguir tomando pedidos, redondeado hacia
     * arriba al siguiente múltiplo de 100.
     *
     * El método viejo tenía antes un `if ($saldo % 100 == 0) return $saldo;`. Es
     * redundante: `ceil()` de un valor que ya es múltiplo de 100 devuelve ese mismo valor.
     * Se saca porque hacía parecer que había dos casos, y hay uno.
     */
    public static function saldoMinimo(): float
    {
        $porcentaje = Configuracion::numero('COBRANZA_SALDO_PORCENTAJE');
        $costoMinimo = Configuracion::numero('COSTO_MINIMO');

        $minimo = $porcentaje * ($costoMinimo / 100);

        return ceil($minimo / 100) * 100;
    }
}
