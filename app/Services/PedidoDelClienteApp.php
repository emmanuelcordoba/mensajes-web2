<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\LogEstadoPedido;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\User;
use App\Support\Direccion;
use App\Support\Ubicacion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lo que un cliente le hace a sus pedidos desde la app: pedir, mirar, aceptar y cancelar.
 *
 * ⚠️ **Las dos escrituras son condicionadas, y por el mismo motivo que las del cadete**: un
 * teléfono repite. Se toca dos veces el botón, se corta la red y la app reintenta. El estado
 * esperado va en el WHERE y sólo sigue el que cambia una fila.
 *
 * ⚠️ **Y antes no miraban el estado.** Es API-3: `destroy()` borraba el pedido en
 * cualquier estado —En curso y Finalizado incluidos, o sea con el cadete en la calle— y
 * `aceptar()` ponía «Aceptado» desde cualquier estado, así que un pedido ya entregado
 * volvía atrás.
 */
class PedidoDelClienteApp
{
    /**
     * Los estados en que el cliente todavía puede cancelar: los que no tienen cadete.
     *
     * Un pedido Asignado ya está en manos de alguien, aunque todavía no lo haya confirmado:
     * desde ahí la cancelación es un llamado a la oficina, no un botón.
     *
     * @var list<string>
     */
    public const SE_PUEDE_CANCELAR = [
        Pedido::ESTADO_SIN_ASIGNAR,
        Pedido::ESTADO_COTIZADO,
        Pedido::ESTADO_ACEPTADO,
        Pedido::ESTADO_RECHAZADO,
        Pedido::ESTADO_CANCELADO,
    ];

    /**
     * Y desde dónde se puede aceptar.
     *
     * «Aceptado» está incluido a propósito: es el mismo paso repetido, y el cliente ya había
     * confirmado la cotización. Al segundo toque se le contesta lo mismo que al primero.
     *
     * @var list<string>
     */
    public const SE_PUEDE_ACEPTAR = [
        Pedido::ESTADO_COTIZADO,
        Pedido::ESTADO_ACEPTADO,
    ];

    /**
     * Y en qué estado un pedido está esperando que el cliente haga algo.
     *
     * ⚠️ **Sólo «Cotizado», y «Aceptado» NO está.** Desde el lado del cliente los dos son
     * «ya contesté o todavía no»: aceptado significa que contestó, y el pedido pasa a esperar
     * a la central. Lo que esta lista alimenta es el aviso de «tenés algo que mirar», y
     * avisarle de un pedido que ya aceptó es mandarlo a una pantalla donde no hay nada que
     * tocar.
     *
     * ⚠️ **«Sin asignar» tampoco.** Ése espera a que la oficina lo cotice: es nuestro turno,
     * no el suyo.
     *
     * @var list<string>
     */
    public const ESPERAN_SU_RESPUESTA = [
        Pedido::ESTADO_COTIZADO,
    ];

    /**
     * Cuántos pedidos esperando respuesta se devuelven como máximo.
     *
     * Medido el 2026-11-26: el cliente con más pedidos tiene 19.387 y los que esperaban algo
     * de él eran 2. El tope está para que esto no pueda convertirse en una consulta grande,
     * no porque se espere llegar.
     */
    public const TOPE_A_RESPONDER = 20;

    /**
     * Cuántos pedidos devuelve el listado cuando nadie pide un límite.
     *
     * ⚠️ **Es un tope de seguridad, no la página.** La app publicada no manda parámetros y
     * espera el historial entero; esto acota el caso patológico sin que nadie note la
     * diferencia. El cliente con más pedidos tiene 19.387 —seis años de historial— y su
     * respuesta pesaba 5.121 KB: quinientos son unos 135 KB, y nadie llega scrolleando al
     * pedido 501 de una lista de tarjetas.
     *
     * Es un cambio de comportamiento para los 22 clientes que pasan de mil, y está tomado a
     * conciencia: lo que pierden es historial que esa pantalla no permite recorrer igual.
     */
    public const TOPE_DEL_LISTADO = 500;

    /** Lo máximo que puede pedir una página, para que `limite` no sea una forma de volver atrás. */
    public const MAXIMO_POR_PAGINA = 100;

    /**
     * Los pedidos del cliente, el más nuevo primero.
     *
     * ⚠️ **Ordena por `created_at` y no por `updated_at`, que es lo que hacía.** El cliente
     * espera «mis últimos pedidos» y no «lo último que la central tocó», que hacía saltar al
     * tope un pedido de hace un mes. Y sobre todo: **paginar por cursor sobre un campo que
     * muta repite o saltea filas**, porque un pedido que se actualiza mientras alguien avanza
     * de página se mueve de lugar. `created_at` no cambia nunca.
     *
     * ⚠️ **Sin parámetros devuelve lo mismo que antes**, hasta el tope. Es lo que deja que la
     * app publicada siga andando sin enterarse: ella no manda nada y recibe su historial.
     *
     * @param  int|null  $limite  Cuántos traer. Null es el tope de seguridad.
     * @param  int|null  $antesDe  El id del último pedido que ya tiene, para traer los
     *                             siguientes. Si no es de este cliente, se ignora.
     * @return Collection<int, Pedido>
     */
    public function suyos(Cliente $cliente, ?int $limite = null, ?int $antesDe = null): Collection
    {
        $consulta = Pedido::query()
            ->where('cliente_id', $cliente->id)
            ->orderByDesc('created_at')
            // Desempata dos pedidos cargados en el mismo instante, que sin esto salen en el
            // orden que la base quiera. Y es lo que hace que el cursor sea exacto: sin un
            // desempate estable, dos pedidos del mismo segundo pueden cruzarse entre páginas.
            ->orderByDesc('id')
            ->with('cadete.user.foto')
            ->limit($limite !== null
                ? min($limite, self::MAXIMO_POR_PAGINA)
                : self::TOPE_DEL_LISTADO);

        $this->desde($consulta, $cliente, $antesDe);

        return $consulta->get();
    }

    /**
     * Corre el cursor: deja sólo lo que viene DESPUÉS del pedido que la app ya tiene.
     *
     * ⚠️ **Es un cursor y no un `OFFSET`**, y la diferencia importa en esta pantalla: con
     * offset, un pedido nuevo cargado mientras el cliente avanza corre todo un lugar y la
     * página siguiente le repite el último que ya vio. Acá la posición es un pedido concreto,
     * así que lo que entra arriba no afecta lo que viene abajo.
     *
     * ⚠️ **La comparación es por el par `(created_at, id)` y no sólo por la fecha**: dos
     * pedidos del mismo instante tienen que quedar de un lado o del otro, nunca en los dos.
     * PostgreSQL compara tuplas directamente, que es exactamente el orden de arriba al revés.
     *
     * ⚠️ **El cursor se resuelve contra los pedidos DE ESTE CLIENTE.** Un id ajeno o
     * inventado no corre nada y la página sale desde el principio: no filtra información de
     * otro cliente ni hace falta contestar un error por un parámetro que la app controla.
     *
     * @param  Builder<Pedido>  $consulta
     */
    protected function desde(Builder $consulta, Cliente $cliente, ?int $antesDe): void
    {
        if ($antesDe === null) {
            return;
        }

        $ultimo = Pedido::query()
            ->where('cliente_id', $cliente->id)
            ->whereKey($antesDe)
            ->first(['id', 'created_at']);

        if ($ultimo === null) {
            return;
        }

        $consulta->whereRaw('(pedidos.created_at, pedidos.id) < (?, ?)', [
            $ultimo->created_at,
            $ultimo->id,
        ]);
    }

    /**
     * Los pedidos que están esperando que el cliente conteste, el más nuevo primero.
     *
     * Es lo que la app pregunta para avisar en la pantalla de inicio y poner el punto en la
     * pestaña, sin tener que traerse el listado y contar.
     *
     * ⚠️ **No se devuelve sólo un número.** La app muestra de qué pedido habla —número y
     * precio— y lleva ahí al tocarlo, y con un contador tendría que pedir el listado igual.
     * Son dos o tres pedidos: el campo que se ahorraría no paga el viaje de más.
     *
     * ⚠️ **Y no entra en `getinicio`**, por lo mismo que la configuración tampoco: eso es el
     * carrusel, que cambia poco y se puede guardar, y esto cambia cuando la central cotiza.
     * Mezclarlos obliga a pedir las dos cosas cada vez que hace falta una.
     *
     * @return Collection<int, Pedido>
     */
    public function aResponder(Cliente $cliente): Collection
    {
        return Pedido::query()
            ->where('cliente_id', $cliente->id)
            ->whereIn('estado', self::ESPERAN_SU_RESPUESTA)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::TOPE_A_RESPONDER)
            ->get();
    }

    /** Si este pedido es de este cliente. */
    public static function esDe(Pedido $pedido, Cliente $cliente): bool
    {
        return $pedido->cliente_id === $cliente->id;
    }

    /**
     * El cliente acepta la cotización.
     *
     * @return bool Si esta llamada fue la que lo movió, o si ya estaba aceptado.
     */
    public function aceptar(Pedido $pedido, User $cuenta): bool
    {
        if (! in_array($pedido->estado, self::SE_PUEDE_ACEPTAR, true)) {
            return false;
        }

        $cambio = Pedido::query()
            ->whereKey($pedido->id)
            ->whereIn('estado', self::SE_PUEDE_ACEPTAR)
            ->update(['estado' => Pedido::ESTADO_ACEPTADO]);

        if ($cambio === 0) {
            return false;
        }

        $pedido->refresh();

        LogEstadoPedido::registrar($pedido, LogEstadoPedido::CLIENTE_APP, userId: $cuenta->id);

        return true;
    }

    /**
     * El cliente cancela el pedido.
     *
     * ⚠️ Es un borrado lógico, como en el sistema viejo: el pedido desaparece de su listado y
     * la fila queda. La condición va en la MISMA escritura, así que si la central le asigna
     * un cadete en ese instante, el pedido no se borra.
     *
     * @return bool Si se pudo cancelar.
     */
    public function cancelar(Pedido $pedido): bool
    {
        return Pedido::query()
            ->whereKey($pedido->id)
            ->whereIn('estado', self::SE_PUEDE_CANCELAR)
            ->delete() > 0;
    }

    /**
     * El cliente carga un pedido desde la app.
     *
     * ⚠️ **El precio lo manda el cliente**, y es el que el servidor le cotizó dando la vuelta
     * por el teléfono: la app guarda `costo` de `cotizar()` y lo devuelve en el alta. O sea
     * que una petición armada a mano crea un pedido con el precio que quiera, incluso cero.
     * El sistema viejo hace lo mismo y no se puede cerrar desde acá: el alta no manda la
     * distancia, así que no hay con qué recalcular. Cerrarlo pide que la cotización se emita
     * firmada o se guarde del lado del servidor, y eso cambia el contrato de la app.
     *
     * ⚠️ `numero` no se asigna: sale de `pedidos_numero_seq` por DEFAULT. El sistema viejo lo
     * resolvía contando documentos.
     *
     * @param  array<string, mixed>  $datos  Ya validados.
     */
    public function crear(array $datos, Cliente $cliente, User $cuenta): Pedido
    {
        return DB::transaction(function () use ($datos, $cliente, $cuenta): Pedido {
            $pedido = new Pedido;

            $pedido->direccion = self::armarDireccion(
                $datos['direccion_origen_calle_altura'],
                $datos['direccion_origen_depto'] ?? null,
                $datos['direccion_origen_localidad'],
            );

            $pedido->destino = self::armarDireccion(
                $datos['direccion_destino_calle_altura'],
                $datos['direccion_destino_depto'] ?? null,
                $datos['direccion_destino_localidad'],
            );

            $pedido->tipo_paquete = $datos['tipo_paquete'];
            $pedido->peso_paquete = $datos['peso_paquete'];
            $pedido->retorno_origen = (bool) $datos['retorno_origen'];
            $pedido->telefono = $datos['telefono'];

            // Quién recibe. El nombre de la columna es heredado —el panel y la API ya la usan
            // para lo mismo— y el cadete la ve en su app, así que no hizo falta nada nuevo:
            // sólo que la app del cliente preguntara.
            $pedido->responsable = $datos['responsable'] ?? null;
            $pedido->detalle = $datos['detalle'] ?? null;

            // ⚠️ Los campos de plata, como texto y con null cuando no vienen: es la
            // convención del resto del sistema y las columnas son nullable.
            $pedido->valor = Pedido::comoMonto((string) $datos['costo']);
            // ⚠️ **Lo que se cobro por la garantia se reconstruye con estos dos juntos**:
            // el cotizador cobra por cada mil de `garantia + valor_declarado`, porque las dos
            // cosas se cubren con la misma garantia. `garantia` guarda solo la plata que el
            // cadete lleva en mano, que es lo que el cadete necesita saber; el valor declarado
            // tiene su columna y no se mezcla.
            //
            // Esto es cierto porque la app cotiza con esos mismos dos valores y manda los dos.
            // Hasta el 2026-12-16 no lo era: con el interruptor de dinero en no, cotizaba con
            // el monto igual y lo mandaba en null. Ver `AltaPage.laGarantia()`.
            $pedido->garantia = self::monto($datos['envia_dinero_monto'] ?? null);
            $pedido->valor_declarado = self::monto($datos['valor_declarado'] ?? null);

            $pedido->estado = Pedido::ESTADO_ACEPTADO;
            $pedido->plataforma_origen = Pedido::PLATAFORMA_APP;
            $pedido->cliente_id = $cliente->id;
            $pedido->user_id = $cuenta->id;
            $pedido->save();

            // Y el recorrido: los mismos dos extremos desarmados, que es lo que no se puede
            // sacar del texto de arriba. Va después del `save()` porque una parada es una fila
            // hija y necesita el `pedido_id`, y adentro de esta transacción porque un pedido a
            // medio escribir no sirve.
            self::ponerElExtremo($pedido, ParadaPedido::ORDEN_DEL_ORIGEN, 'origen', $datos);
            self::ponerElExtremo($pedido, ParadaPedido::ORDEN_DEL_DESTINO, 'destino', $datos);

            LogEstadoPedido::registrar($pedido, LogEstadoPedido::CLIENTE_APP, userId: $cuenta->id);

            // `numero` lo escribe PostgreSQL al insertar.
            return $pedido->refresh();
        });
    }

    /**
     * Guarda un extremo como parada del recorrido: calle, depto, localidad, coordenadas y
     * `place_id`.
     *
     * ⚠️ **Es lo que hasta ahora se tiraba.** La app manda los campos separados y además tiene
     * el punto del autocompletado; el servidor pegaba todo en un texto y perdía el resto. Con
     * eso, lo único que se podía ofrecer como «dirección reciente» era una tira de texto que
     * para cotizar había que volver a geocodificar: una llamada a Google por cada sugerencia
     * que el cliente toca, adivinando sobre un texto que ya fue ambiguo una vez.
     *
     * ⚠️ **El punto es opcional y la parada se escribe igual.** La app publicada no lo manda,
     * y la calle y la localidad sí: esa parada queda sin coordenadas, que es un estado normal
     * y permanente de la tabla. Que no entre un `place_id` sin coordenadas lo cuida
     * `ParadaPedido::ponerElPunto()`, que es donde está esa regla para los tres caminos que
     * escriben pedidos, y además un CHECK en la tabla.
     *
     * ⚠️ **La localidad es la que mandó la persona**, no una que el servidor haya verificado.
     * Es la diferencia con la API de integración, que escribe en esta misma columna la que
     * devolvió Google.
     *
     * Se asignan una por una, como el resto de lo que escribe este servicio: lo que entra es
     * una lista escrita acá y no lo que venga en el cuerpo.
     *
     * @param  int  $orden  La posición en el recorrido: hoy 1 el origen y 2 el destino.
     * @param  'origen'|'destino'  $extremo  El prefijo con que los nombra el cuerpo del alta.
     * @param  array<string, mixed>  $datos  Ya validados.
     */
    protected static function ponerElExtremo(Pedido $pedido, int $orden, string $extremo, array $datos): void
    {
        $campo = 'direccion_'.$extremo.'_';

        $lat = $datos[$campo.'lat'] ?? null;
        $lon = $datos[$campo.'lon'] ?? null;
        $placeId = $datos[$campo.'place_id'] ?? null;

        $punto = new Ubicacion;
        $punto->placeId = is_string($placeId) && $placeId !== '' ? $placeId : null;
        $punto->lat = is_numeric($lat) ? (float) $lat : null;
        $punto->lng = is_numeric($lon) ? (float) $lon : null;

        $pedido->ponerLaParada(
            $orden,
            $datos[$campo.'calle_altura'],
            $datos[$campo.'depto'] ?? null,
            $datos[$campo.'localidad'],
            $punto,
        );
    }

    /**
     * El formato vive en `Support\Direccion` y no acá, porque lo necesitan dos lados: el
     * pedido y las direcciones guardadas del cliente, que tienen que verse igual y además
     * mantener en sincronía `clientes.direccion`, la que lee el panel.
     */
    protected static function armarDireccion(string $calleYAltura, ?string $depto, string $localidad): string
    {
        return Direccion::armar($calleYAltura, $depto, $localidad);
    }

    /** Un monto que puede no venir. */
    protected static function monto(mixed $valor): ?string
    {
        return is_numeric($valor) ? Pedido::comoMonto((string) $valor) : null;
    }
}
