<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El índice que necesita el listado de pedidos de la app del cliente.
 *
 * Es el gemelo de `idx_pedidos_cadete_fecha`, que resolvió lo mismo para la pantalla de
 * historial del cadete: `cliente_id` primero porque es la igualdad, la fecha después porque
 * es el rango por el que se ordena y se pagina.
 *
 * ## Por qué, con los números
 *
 * El endpoint devolvía **todos** los pedidos del cliente, sin límite, en cada apertura de la
 * pestaña y en cada pull-to-refresh. Medido el 2026-11-26 sobre los 2.932 clientes de la app
 * con al menos un pedido: la mediana tiene 2, el p90 tiene 50, el p99 tiene 657 y **el peor
 * tiene 19.387**, con historial desde 2020. No es un caso aislado: el top 5 es 19.387, 5.406,
 * 4.586, 4.102 y 3.046.
 *
 * Para ese cliente, la respuesta eran **5.121 KB en 1.572 ms**. De esos 19.387 pedidos, los
 * que esperaban algo de él eran **2**.
 *
 * ⚠️ **Paginar sin este índice no alcanzaba.** Con `LIMIT 20`, PostgreSQL seguía haciendo un
 * *Bitmap Heap Scan* de las 19.387 filas del cliente y un *top-N sort* encima —4.279 buffers—
 * porque el único índice servible era `pedidos_cliente_id_index`, que no sabe nada del orden.
 * O sea: bajaba lo que viajaba por la red, pero no lo que la base leía del disco. Con el
 * índice compuesto, camina el índice y corta en 20.
 *
 * ## Las tres decisiones de forma
 *
 * ⚠️ **`created_at` y no `updated_at`**, aunque el listado ordenaba por `updated_at`. Dos
 * motivos, y el segundo es el que no se puede negociar: el cliente espera ver «mis últimos
 * pedidos» y no «lo último que la central tocó»; y **paginar por cursor sobre un campo que
 * muta repite o saltea filas**, porque un pedido que se actualiza mientras alguien avanza de
 * página se mueve de lugar. `created_at` no cambia nunca.
 *
 * ⚠️ **`DESC` explícito en las dos columnas.** PostgreSQL puede recorrer un índice ascendente
 * hacia atrás, así que para un solo orden daría igual; acá no, porque son dos columnas y el
 * orden es `created_at DESC, id DESC`. Un índice `(cliente_id, created_at, id)` ascendente no
 * sirve para ese par sin un paso de ordenamiento.
 *
 * ⚠️ **Parcial sobre `deleted_at IS NULL`.** El listado nunca muestra pedidos borrados, y en
 * esta tabla no son pocos: hay 56.811 borrados lógicos —los cancelados y los rechazados viven
 * sólo así—. Dejarlos afuera hace el índice más chico y evita que el recorrido tenga que
 * descartarlos de a uno.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
        | ⚠️ **NO lleva `CONCURRENTLY`**, y conviene saber por qué: una migración de Laravel
        | corre dentro de una transacción y PostgreSQL no admite `CREATE INDEX CONCURRENTLY`
        | ahí adentro. Un índice normal sobre 971.357 filas toma un lock que **bloquea las
        | escrituras** mientras lo construye; son segundos, no minutos, pero en la tabla más
        | caliente del sistema.
        |
        | Si se aplica con la app en producción y eso no es aceptable, el camino es correr el
        | `CREATE INDEX CONCURRENTLY` a mano antes de desplegar y dejar que esta migración no
        | encuentre nada que hacer: por eso es `IF NOT EXISTS`.
        */
        DB::statement(
            'CREATE INDEX IF NOT EXISTS idx_pedidos_cliente_fecha ON pedidos '
            .'(cliente_id, created_at DESC, id DESC) WHERE deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS idx_pedidos_cliente_fecha');
    }
};
