<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Borrarle los datos a un cliente que ya está dado de baja.
 *
 * Es el borrado definitivo de la pantalla de clientes de /admin, y el que ejerce una
 * persona que pide que le saquen sus datos. La baja lógica ya pasó —el cliente no
 * aparece y sus pedidos quedaron dados de baja con él—, y lo que falta es la otra mitad.
 *
 * ## Dos caminos, y el botón elige solo
 *
 * | El cliente…        | Qué pasa con su fila | Por qué                                   |
 * |--------------------|----------------------|-------------------------------------------|
 * | no tiene pedidos   | **se borra**         | nada la frena, y borrar es más limpio      |
 * | tiene pedidos      | **se vacía**         | `pedidos.cliente_id` es NO ACTION          |
 *
 * ⚠️ **Los pedidos no se borran nunca.** Son envíos que alguien entregó y cobró, con su
 * historial de estados colgando: la liquidación de los cadetes y las estadísticas los
 * leen, y siguen valiendo aunque el cliente ya no exista. Es la misma decisión del
 * 2026-12-18 para las cuentas. Lo que cambió el 2026-12-19 es que un pedido ya no frena
 * el borrado: lo desvía al otro camino.
 *
 * ## Sacar la fila no borraba los datos
 *
 * ⚠️ **ÉSTE ES EL MOTIVO POR EL QUE ESTO TOCA `pedidos`.** El pedido guarda su propia
 * copia de los datos del cliente, así que borrar la fila de `clientes` dejaba a la
 * persona entera en la base. Medido sobre la copia de producción el 2026-12-19, de los
 * 472.362 pedidos con `cliente_id`:
 *
 * - **331.519 (70%)** tienen el mismo `telefono` que su cliente.
 * - **218.511 (46%)** tienen la misma `direccion`.
 * - 18.513 tienen el mismo `nombre_cliente`.
 *
 * Por eso se vacían `nombre_cliente` y `telefono` en los pedidos del cliente: son
 * identificadores puros, sin valor operativo después del viaje.
 *
 * ⚠️ **`direccion`, `destino`, `detalle` y `responsable` se conservan, a propósito.** La
 * dirección es dato personal, pero también es adónde fue el cadete, y es lo que permite
 * reconstruir un reclamo viejo. Es una decisión tomada a sabiendas, no un olvido: si
 * alguna vez se decide lo contrario, el lugar es `datosDelPedido()`.
 *
 * ## Qué pasa con cada cosa
 *
 * | Dónde                       | Qué se hace                  | Por qué                              |
 * |-----------------------------|------------------------------|--------------------------------------|
 * | `clientes`                  | se borra, o se vacía         | según arrastre pedidos o no           |
 * | su cuenta de la app         | ídem, por su propio servicio | sin cliente no sirve para nada        |
 * | `direcciones_clientes`      | **se borran**                | es la libreta del cliente, nada más   |
 * | `pedidos`                   | nombre y teléfono, afuera    | el resto es historia                  |
 * | `users.cliente_asignado_id` | **nada: frena**              | no es historia, es configuración viva |
 *
 * ⚠️ **La cuenta de la app se va con el cliente**, como el legajo del cadete se lleva la
 * suya, y con la misma regla de dos caminos: `BorradoDefinitivoDeCuenta` si no arrastra
 * nada, `AnonimizacionDeCuenta` si tiene pedidos propios. Son 3.322 de los 7.316
 * clientes con cuenta los que caen en el segundo caso.
 *
 * ⚠️ **Todo en una transacción**: o pasa todo o no pasa nada. El cliente se resuelve
 * primero y la cuenta después, y eso es lo que le permite a `BorradoDefinitivoDeCuenta`
 * aceptar: con la fila del cliente borrada —o con su `user_id` en NULL— la cuenta deja
 * de figurar en un comercio de la app.
 */
class BorradoDefinitivoDeCliente
{
    /** Lo que queda escrito en el nombre, y lo que la pantalla termina mostrando. */
    public const NOMBRE = 'Cliente borrado';

    /** El relleno de las dos columnas NOT NULL que no se pueden dejar vacías. */
    public const SIN_DATO = '—';

    /**
     * Por qué no se le pueden borrar los datos, o null si se puede.
     *
     * Quedan dos condiciones, las dos sobre el cliente de destino:
     *
     * - **Que esté dado de baja.** Primero la baja, que es reversible, y recién después
     *   esto.
     * - **Que ninguna cuenta de panel lo tenga asignado.** Es lo único que todavía frena,
     *   y a propósito: `users.cliente_asignado_id` no es historia sino configuración
     *   viva —alguien de la oficina que sólo puede ver este comercio—. Se desasigna y
     *   listo, y por eso el mensaje lo dice.
     *
     * ⚠️ **Los pedidos ya no frenan**, que es el cambio del 2026-12-19. Antes un solo
     * pedido negaba el borrado; ahora manda al cliente por el camino de vaciar la fila.
     *
     * ⚠️ **La cuenta de la app tampoco frena ya.** Antes se le preguntaba a
     * `BorradoDefinitivoDeCuenta` si la cuenta se podía borrar, y su no era el no del
     * cliente. Ahora la cuenta tiene su propio segundo camino, así que siempre hay algo
     * que hacer con ella.
     *
     * ⚠️ Las preguntas sobre **quién** pide viven en `ClientePolicy::forceDelete()`,
     * igual que en la baja. Acá sólo está lo que depende del cliente.
     */
    public static function porQueNo(Cliente $cliente): ?string
    {
        if (! $cliente->trashed()) {
            return 'El cliente '.self::comoSeLlama($cliente).' no está dado de baja.'
                .' Borrarle los datos es sólo para los que ya lo están.';
        }

        if ($cliente->anonimizado_at !== null) {
            return 'Al cliente ya le borraron los datos.';
        }

        $asignado = self::cuentasDePanelQueLoTienenAsignado($cliente);

        if ($asignado > 0) {
            return 'El cliente '.self::comoSeLlama($cliente).' está asignado a '
                .self::cifra($asignado).($asignado === 1 ? ' cuenta de panel' : ' cuentas de panel')
                .'. Eso no es historia sino un permiso vigente: desasignalo primero y volvé.';
        }

        return null;
    }

    /**
     * Si al cliente se le puede sacar la fila, o hay que vaciarla en su lugar.
     *
     * Un solo pedido alcanza para que no: `pedidos.cliente_id` apunta a `clientes` con
     * NO ACTION, así que el `forceDelete()` sería un error de clave foránea. Es
     * exactamente el 500 que se veía cuando esta pantalla no tenía política.
     *
     * ⚠️ `withTrashed()`. Una fila dada de baja **sigue siendo una fila con la clave
     * foránea puesta**, y la base no distingue: sin esto el conteo diría cero y el
     * borrado reventaría igual. Y acá no es un caso raro sino el normal, porque
     * `BajaDeCliente` da de baja todos los pedidos del cliente.
     */
    public static function seSacaLaFila(Cliente $cliente): bool
    {
        return self::pedidosDe($cliente)->count() === 0;
    }

    /**
     * Qué va a pasar, para poder decirlo antes de apretarlo.
     *
     * La pantalla muestra las tres cosas: qué se hace con la fila del cliente, qué se
     * borra, y qué se conserva. Una advertencia que dice «se borrarán sus datos
     * asociados» no es una advertencia; lo que hace falta es el número.
     *
     * @return array{cliente: string, se_saca_la_fila: bool, pedidos: int, direcciones: int, cuenta: string|null, cuenta_en_servicio: bool, se_saca_la_cuenta: bool|null, se_borran_de_la_cuenta: array<string, int>}
     */
    public static function queArrastra(Cliente $cliente): array
    {
        $cuenta = self::cuentaDeLaApp($cliente);

        return [
            'cliente' => self::comoSeLlama($cliente),
            'se_saca_la_fila' => self::seSacaLaFila($cliente),
            'pedidos' => self::pedidosDe($cliente)->count(),
            'direcciones' => self::direccionesDe($cliente)->count(),
            'cuenta' => $cuenta?->email,
            'cuenta_en_servicio' => $cuenta !== null && ! $cuenta->trashed(),
            'se_saca_la_cuenta' => $cuenta === null ? null : self::seSacaLaCuenta($cuenta, $cliente),
            'se_borran_de_la_cuenta' => $cuenta === null
                ? []
                : array_filter(BorradoDefinitivoDeCuenta::queArrastra($cuenta)['se_borran']),
        ];
    }

    /**
     * El borrado. Devuelve qué se hizo.
     *
     * @return array{se_saco_la_fila: bool, pedidos: int, direcciones: int, cuenta: string|null, se_saco_la_cuenta: bool|null}
     *
     * @throws RuntimeException Si la regla lo niega.
     */
    public function ejecutar(Cliente $cliente, ?User $autor = null): array
    {
        $motivo = self::porQueNo($cliente);

        if ($motivo !== null) {
            // Llegar acá significa que la pantalla ofreció algo que la regla niega.
            throw new RuntimeException($motivo);
        }

        $id = $cliente->id;
        $numero = $cliente->numero;
        $comoSeLlama = self::comoSeLlama($cliente);
        $cuenta = self::cuentaDeLaApp($cliente);
        $sacarLaFila = self::seSacaLaFila($cliente);

        $resultado = DB::transaction(function () use ($cliente, $cuenta, $autor, $sacarLaFila): array {
            // La libreta de direcciones se va entera, por los dos caminos: son datos
            // personales puros, sin nada histórico colgando.
            $direcciones = self::direccionesDe($cliente)->forceDelete();

            /*
            | ⚠️ El cliente PRIMERO, y es lo que hace que la cuenta se pueda resolver
            | después: mientras su fila exista Y lo apunte, la cuenta figura en un
            | comercio de la app y `BorradoDefinitivoDeCuenta` la rechaza. Por eso el
            | camino de vaciar pone `user_id` en NULL, y no sólo por higiene.
            */
            $pedidos = $sacarLaFila ? 0 : self::pedidosDe($cliente)->update(self::datosDelPedido());

            if ($sacarLaFila) {
                // `forceDelete()` y no `delete()`: usa SoftDeletes y ya está dado de baja,
                // así que un `delete()` no sacaría la fila.
                $cliente->forceDelete();
            } else {
                $cliente->forceFill(self::comoQueda())->saveQuietly();
            }

            if ($cuenta === null) {
                return ['pedidos' => $pedidos, 'direcciones' => $direcciones, 'se_saco_la_cuenta' => null];
            }

            /*
            | ⚠️ **LA CUENTA QUE TODAVÍA ESTÁ EN SERVICIO SE DA DE BAJA ACÁ, y hace
            | falta.** La baja del cliente debería haberse llevado su cuenta, pero hay
            | clientes dados de baja por caminos viejos cuya cuenta quedó viva —el
            | cliente 11000 de producción es uno—. Los dos servicios de abajo exigen una
            | cuenta dada de baja, así que sin esto tiraban `RuntimeException`, la
            | transacción volvía atrás entera y la pantalla se quedaba con el cartel de
            | confirmación puesto, como si el botón no hiciera nada.
            |
            | Y además corresponde: dejar viva la cuenta de alguien a quien se le
            | borraron los datos es dejarlo entrar a la app.
            */
            if (! $cuenta->trashed()) {
                $cuenta->delete();
            }

            // La cuenta por su propio servicio, que es el que sabe de sesiones, passkeys,
            // tokens y reportes. Deja su propio renglón en el log, que es lo correcto: son
            // dos filas distintas.
            $sacarLaCuenta = BorradoDefinitivoDeCuenta::porQueNo($cuenta) === null;

            $sacarLaCuenta
                ? (new BorradoDefinitivoDeCuenta)->ejecutar($cuenta, $autor)
                : (new AnonimizacionDeCuenta)->ejecutar($cuenta, $autor);

            return ['pedidos' => $pedidos, 'direcciones' => $direcciones, 'se_saco_la_cuenta' => $sacarLaCuenta];
        });

        // ⚠️ `warning` y no `info`: no se deshace, por ninguno de los dos caminos. La baja
        // de un cliente escribe `info`, porque se puede restaurar; esto no. Y el nombre
        // viejo va en el renglón porque después de esto no está en ningún otro lado.
        Log::warning('Borrado de datos de cliente', [
            'cliente_id' => $id,
            'numero' => $numero,
            'cliente' => $comoSeLlama,
            'se_saco_la_fila' => $sacarLaFila,
            'cuenta' => $cuenta?->email,
            'autor' => $autor?->email,
            'resultado' => $resultado,
        ]);

        return array_merge(
            ['se_saco_la_fila' => $sacarLaFila, 'cuenta' => $cuenta?->email],
            $resultado,
        );
    }

    /**
     * Cómo queda la fila del cliente: todo lo que identifica a la persona, afuera.
     *
     * ⚠️ `direccion` y `telefono` son NOT NULL, así que van con relleno y no con NULL.
     * `nombre_mostrado` es una columna GENERADA a partir de `nombre`, `nombres` y
     * `apellidos`: no se escribe, se la deja calcular, y con `nombre` puesto no puede
     * quedar en NULL —que violaría su propio NOT NULL—.
     *
     * ⚠️ `numero` se conserva. No es un dato de la persona sino la referencia con la que
     * la oficina busca el pedido viejo, y además es UNIQUE: liberarlo haría que el
     * próximo cliente heredara el número de uno borrado.
     *
     * ⚠️ `deleted_at` se conserva: el cliente sigue dado de baja. Lo que se agrega es
     * `anonimizado_at`, que es lo que distingue «no aparece» de «ya no se sabe quién era».
     *
     * @return array<string, mixed>
     */
    protected static function comoQueda(): array
    {
        return [
            'nombre' => self::NOMBRE,
            'nombres' => null,
            'apellidos' => null,
            'nombre_empleado' => null,
            'direccion' => self::SIN_DATO,
            'telefono' => self::SIN_DATO,
            'fcm_token' => null,
            'user_id' => null,
            'anonimizado_at' => Carbon::now(),
        ];
    }

    /**
     * Qué se le vacía al pedido, que es lo mínimo que lo anonimiza.
     *
     * Sólo los dos identificadores. Ver el docblock de la clase para por qué la dirección
     * no está acá.
     *
     * ⚠️ **`nombre_cliente` se reemplaza y no se anula, y es importante.** La tentación
     * es ponerlo en NULL y confiar en que la pantalla lea el nombre del cliente, pero
     * `Pedido::nombreDelCliente()` resuelve `$cliente?->nombre_mostrado ?? $this->nombre_cliente`
     * y **`belongsTo` no trae los dados de baja** —lo dice su propio docblock—. El cliente
     * queda dado de baja para siempre, así que la relación da null y el pedido se caería
     * al nombre suelto: con NULL ahí, el pedido quedaría sin nadie. Con el texto puesto,
     * dice «Cliente borrado» por los dos caminos.
     *
     * @return array<string, mixed>
     */
    protected static function datosDelPedido(): array
    {
        return [
            'nombre_cliente' => self::NOMBRE,
            'telefono' => null,
        ];
    }

    /**
     * Si a la cuenta se le puede sacar la fila, descontando este comercio.
     *
     * ⚠️ Descontando este mismo comercio: para la cuenta, el cliente que se está por
     * resolver es un «comercio de la app», y sin descontarlo se frenaría siempre. En
     * `ejecutar()` no hace falta el descuento porque para cuando se pregunta la fila del
     * cliente ya se borró o ya dejó de apuntarla; acá sí, porque esto se usa para dibujar
     * la advertencia antes de tocar nada.
     */
    protected static function seSacaLaCuenta(User $cuenta, Cliente $cliente): bool
    {
        // ⚠️ No se pregunta por `trashed()`: si la cuenta sigue en servicio, `ejecutar()`
        // le da la baja antes de resolverla. Preguntarlo acá haría que la advertencia
        // anunciara el camino equivocado justo en ese caso.
        return BorradoDefinitivoDeCuenta::loQueFrena($cuenta, $cliente) === [];
    }

    /**
     * Los pedidos del cliente, los dados de baja incluidos. Ver `seSacaLaFila()`.
     *
     * @return Builder<Pedido>
     */
    protected static function pedidosDe(Cliente $cliente)
    {
        return Pedido::withTrashed()->where('cliente_id', $cliente->id);
    }

    /**
     * Las direcciones guardadas del cliente, las dadas de baja incluidas.
     *
     * @return Builder<DireccionCliente>
     */
    protected static function direccionesDe(Cliente $cliente)
    {
        return DireccionCliente::withTrashed()->where('cliente_id', $cliente->id);
    }

    /** Cuántas cuentas de panel lo tienen asignado, que es lo único que frena. */
    protected static function cuentasDePanelQueLoTienenAsignado(Cliente $cliente): int
    {
        return User::withTrashed()->where('cliente_asignado_id', $cliente->id)->count();
    }

    /**
     * La cuenta con la que el cliente entra a la app, si vino de la app.
     *
     * ⚠️ `withTrashed()`: la baja del cliente dio de baja también su cuenta, así que la
     * relación normal diría que no tiene, justo en el caso normal. Es la misma advertencia
     * que `BorradoDefinitivoDeCadete::queArrastra()`.
     */
    protected static function cuentaDeLaApp(Cliente $cliente): ?User
    {
        return $cliente->user_id === null
            ? null
            : User::withTrashed()->find($cliente->user_id);
    }

    /**
     * Cómo se nombra al cliente en un mensaje para alguien.
     *
     * Por número y nombre, que es como lo busca la oficina, igual que el selector de
     * comercios del panel.
     */
    protected static function comoSeLlama(Cliente $cliente): string
    {
        return 'N° '.$cliente->numero.' · '.$cliente->nombre_mostrado;
    }

    /** Con separador de miles, como el resto de las cifras del panel. */
    protected static function cifra(int $cuantos): string
    {
        return number_format($cuantos, 0, ',', '.');
    }
}
