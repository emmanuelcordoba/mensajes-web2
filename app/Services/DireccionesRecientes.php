<?php

namespace App\Services;

use App\Models\Cliente;
use App\Models\ParadaPedido;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as ConstructorDeConsulta;
use Illuminate\Support\Facades\DB;

/**
 * Los lugares que el cliente usó últimamente, para ofrecérselos en el alta sin que tenga que
 * administrar nada.
 *
 * Un cliente de cadetería repite destinos: su local, su depósito, tres o cuatro clientes
 * habituales. Guardar direcciones a mano sólo lo hace quien se toma el trabajo; esto aparece
 * solo.
 *
 * ⚠️ **No hay tabla nueva.** Sale de las paradas de los propios pedidos del cliente, que es lo
 * que 3/8 empezó a guardar. Antes de 3/8 esto no se podía ofrecer: lo único que quedaba de un
 * pedido era el texto de una línea, y para cotizar sobre él había que volver a geocodificar
 * —una llamada a Google por cada sugerencia que el cliente toca, adivinando sobre un texto que
 * ya fue ambiguo una vez—.
 *
 * ⚠️ **Sólo las que tienen `place_id`.** Una parada con coordenadas pero sin `place_id` se
 * puede rutear, pero no se puede deduplicar por lugar, y sin eso la lista muestra la misma
 * esquina cuatro veces. Las de los pedidos anteriores a 3/8 no tienen ninguno de los dos.
 *
 * ## Medido, y no hace falta ningún índice nuevo
 *
 * 3/8 dejó anotado que el índice de esto se decidía acá, con la consulta escrita y un EXPLAIN
 * delante. Medido sobre 400.000 pedidos, 800.000 paradas —280.000 con punto—, 5.000 clientes y
 * 50.000 direcciones guardadas, el plan usa tres índices que **ya existen**:
 *
 * - `pedidos_cliente_id_index` para encontrar los pedidos del cliente (Bitmap Index Scan).
 * - `paradas_una_por_orden_en_el_pedido`, el de 3/8, para traer sus paradas (Index Scan).
 * - `direcciones_sin_repetir_por_cliente`, el de 1/8, para descartar las ya guardadas (**Index
 *   Only Scan**).
 *
 * El peor cliente de esa muestra —323 pedidos, 13 lugares distintos, 10 guardados— sale en
 * **3,6 ms**; el promedio de veinte clientes, 7,5 ms.
 *
 * ⚠️ **Que el tercero sirva es consecuencia de deduplicar por `(place_id, depto)`.** Ese índice
 * es `(cliente_id, place_id, depto)` con `NULLS NOT DISTINCT`, y existe porque 1/8 necesitaba
 * impedir la dirección repetida. Excluyendo por `place_id` solo, el anti-join no podría usarlo
 * de la misma forma, además de esconderle al cliente las otras oficinas de una torre.
 */
class DireccionesRecientes
{
    /**
     * Cuántas se ofrecen.
     *
     * Es una lista para elegir de un toque, no un historial: a partir de ocho la pantalla pide
     * scroll y deja de ser más rápida que el buscador, que es lo único que justifica que esto
     * exista. El tope de las guardadas es 10 y son otra cosa —ésas el cliente las eligió—.
     */
    public const CUANTAS = 8;

    /**
     * Los últimos lugares distintos que usó, el más reciente primero.
     *
     * @return Collection<int, ParadaPedido>
     */
    public function suyas(Cliente $cliente, int $cuantas = self::CUANTAS): Collection
    {
        /** @var Collection<int, ParadaPedido> */
        return ParadaPedido::query()
            ->fromSub($this->candidatas($cliente), 'paradas_pedidos')
            // El orden que el cliente espera es por último uso y no por frecuencia: lo de ayer
            // es más probable que lo de hace tres meses, aunque lo de hace tres meses lo haya
            // repetido diez veces.
            ->orderByDesc('usada_en')
            // Desempata dos lugares usados en el mismo instante, que sin esto salen en el orden
            // que la base quiera. Es lo mismo que hace el listado de pedidos.
            ->orderByDesc('pedido_id')
            ->limit($cuantas)
            ->get();
    }

    /**
     * La consulta de adentro: una parada por lugar, la del uso más reciente.
     *
     * ⚠️ **`DISTINCT ON` es de PostgreSQL y acá es lo correcto**, no un atajo. Lo que hace
     * falta es «una fila por lugar, y que sea la del pedido más nuevo», y con `GROUP BY` eso
     * son dos pasadas o una subconsulta correlacionada por lugar. Esta base es PostgreSQL 18 y
     * el esquema ya usa cosas que no son portables —índices únicos parciales, `NULLS NOT
     * DISTINCT`, `btrim` en los CHECK—, así que fingir portabilidad acá no compraría nada.
     *
     * ⚠️ **La clave del lugar es `(place_id, depto)` y no el `place_id` solo**, igual que el
     * índice que impide repetir una dirección guardada. Dos oficinas de la misma torre
     * comparten el `place_id` de Google y son dos lugares distintos para el cliente. Y acá
     * importa doblemente por el filtro de abajo: deduplicando por `place_id` solo, el cliente
     * que guarda «Torre X 3B» dejaría de ver «Torre X 5A» entre sus recientes para siempre,
     * porque las dos colapsarían en una y esa una quedaría excluida.
     *
     * `IS NOT DISTINCT FROM` es la igualdad que trata dos NULL como iguales, que es lo que se
     * quiere: la mayoría de las paradas no tiene depto, y con un `=` común ninguna de ésas
     * coincidiría nunca con una guardada.
     */
    protected function candidatas(Cliente $cliente): ConstructorDeConsulta
    {
        return DB::table('paradas_pedidos')
            ->join('pedidos', 'pedidos.id', '=', 'paradas_pedidos.pedido_id')
            ->where('pedidos.cliente_id', $cliente->id)
            // Un pedido cancelado está borrado lógicamente, y su dirección no deja de existir
            // por eso: el cliente la usó. Pero sí se excluye, porque la lista mira hacia
            // adelante y ofrecer el destino de un pedido que él mismo canceló es raro.
            ->whereNull('pedidos.deleted_at')
            ->whereNotNull('paradas_pedidos.place_id')
            ->whereNotExists(fn (ConstructorDeConsulta $guardadas): ConstructorDeConsulta => $guardadas
                ->select(DB::raw('1'))
                ->from('direcciones_clientes')
                ->where('direcciones_clientes.cliente_id', $cliente->id)
                ->whereNull('direcciones_clientes.deleted_at')
                ->whereColumn('direcciones_clientes.place_id', 'paradas_pedidos.place_id')
                ->whereRaw('direcciones_clientes.depto IS NOT DISTINCT FROM paradas_pedidos.depto'))
            ->selectRaw(
                'DISTINCT ON (paradas_pedidos.place_id, paradas_pedidos.depto) '
                .'paradas_pedidos.*, pedidos.created_at AS usada_en'
            )
            // `DISTINCT ON` obliga a que el ORDER BY empiece por sus mismas expresiones, y de
            // cada grupo se queda con la primera fila: por eso el desempate es por fecha
            // descendente, que es el uso más reciente de ese lugar.
            //
            // ⚠️ Tiene que ser la MISMA expresión con la que ordena la consulta de afuera. Con
            // `pedidos.id DESC` acá y `usada_en DESC` allá, un pedido cargado con fecha vieja
            // —el ETL los migra así— haría que el grupo se quede con la fila de un uso y la
            // lista se ordene por la fecha de otro. `id` queda sólo como desempate entre dos
            // pedidos del mismo instante, que es lo que hace el listado del cliente.
            ->orderByRaw(
                'paradas_pedidos.place_id, paradas_pedidos.depto, pedidos.created_at DESC, pedidos.id DESC'
            );
    }
}
