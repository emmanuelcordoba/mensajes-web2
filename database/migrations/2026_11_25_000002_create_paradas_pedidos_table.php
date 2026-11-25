<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Los puntos de un pedido, en orden: de dónde sale, a dónde va y —cuando exista— lo que haya
 * en el medio.
 *
 * Hoy `pedidos.direccion` y `pedidos.destino` son **un solo texto cada uno**, armado pegando
 * «calle altura» y «, localidad» al crear el pedido. La app manda los campos separados y además
 * tiene el `place_id` y las coordenadas del autocompletado, y **todo eso se tira**: queda una
 * tira de texto. En todo el sistema no hay coordenadas de ningún pedido.
 *
 * La consecuencia concreta es que lo único que se podría ofrecer como «dirección reciente» es
 * ese texto, que para cotizar hay que volver a geocodificar: una llamada a Google por cada
 * sugerencia que el cliente toca, adivinando sobre un texto que ya fue ambiguo una vez. Por eso
 * 4/8 depende de esto.
 *
 * ## Por qué una tabla y no doce columnas en `pedidos`
 *
 * Está planteado permitir más de dos puntos por pedido: que el cadete tenga un recorrido. Con
 * dos puntos, `Pedido::ESTADOS` alcanza para describir el avance —«En curso» significa «retiró
 * en el origen, va al destino»— y no hace falta guardar nada por punto. Con cuatro no: el
 * pedido está «En curso» mientras la parada 2 de 4 está hecha, y de `estado` no se puede sacar
 * cuál. Ahí aparece la necesidad de estado por parada, y los extremos la necesitan igual que
 * los del medio: el origen se completa (retiró) y el destino se completa (entregó).
 *
 * Por eso **el origen y el destino son paradas**, no dos casos aparte. Si acá estuvieran sólo
 * los puntos intermedios, el recorrido quedaría partido en dos tablas con la misma información
 * modelada de dos formas distintas, y agregarle `completada_at` a una parada obligaría a
 * duplicar esa columna en `pedidos` para los dos extremos.
 *
 * ⚠️ **`pedidos.direccion` y `pedidos.destino` NO se tocan y no se van a ir.** Son el texto de
 * una línea que leen 23 archivos: la grilla del panel, el cupón, el resource del cadete, los
 * tres requests de alta y el ETL. Hacerlos hacer un join para mostrar «de dónde a dónde» sería
 * cambiar 23 lugares por nada. Un pedido con recorrido se sigue mostrando como origen → destino
 * en los listados; las paradas aparecen cuando se lo abre.
 *
 * ## Una fila existe sólo si dice algo
 *
 * Los 959.973 pedidos que ya existen no tienen nada de esto y no se puede reconstruir: lo que
 * pasó, pasó. **No hay backfill**, y es la ventaja concreta de la tabla sobre las columnas: no
 * se escriben casi dos millones de filas vacías para los pedidos viejos. Un pedido tiene cero
 * paradas —el caso normal: todos los anteriores a esta versión, los que carga el panel y los
 * que manda la app publicada— o las que se le pudieron registrar.
 *
 * Y «cero paradas» es un estado permanente, no provisorio: el panel va a seguir cargando
 * direcciones en texto libre.
 *
 * ⚠️ Casi todo es nullable porque los tres caminos que escriben pedidos tienen datos distintos,
 * y la tabla no puede exigir lo que uno de ellos no tiene:
 *
 * - La app de clientes manda `calle_altura`, `depto` y `localidad` siempre, y el punto sólo si
 *   la persona eligió del autocompletado.
 * - La API de integración recibe la dirección como **un texto libre de 255** y no tiene campo
 *   de depto, así que no hay de dónde sacar una «calle y altura» de 40 sin cortar a ciegas:
 *   llega con localidad y punto, y sin `calle_altura`.
 * - El panel no tiene ninguno de los dos, y por eso sus pedidos no tienen paradas.
 *
 * Lo que la tabla sí puede exigir, y exige, es que la fila no sea toda nula.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('paradas_pedidos', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->foreignId('pedido_id')->constrained('pedidos');

            /**
             * La posición en el recorrido, desde 1.
             *
             * ⚠️ **El origen es siempre `orden` 1 y el destino es el más alto**, y la
             * convención no es decorativa: los dos extremos se registran por separado y uno
             * puede faltar. Cuando la API de integración cotiza y Google resuelve el destino
             * pero no el origen, la única fila del pedido es la del destino, con `orden` 2. Si
             * el orden se asignara por llegada, esa fila quedaría como «la primera parada» y el
             * pedido mentiría sobre de dónde salió.
             */
            $tabla->unsignedSmallInteger('orden');

            // Los largos son los que ya valida el alta de la app —40, 10 y 30 en
            // `CrearPedidoRequest`— y los mismos de `direcciones_clientes`: una dirección
            // guardada tiene que entrar siempre en una parada.
            $tabla->string('calle_altura', 40)->nullable();
            $tabla->string('depto', 10)->nullable();
            $tabla->string('localidad', 30)->nullable();

            // `double` y `lon` para que coincida con `cadetes.ubicacion_lat` / `ubicacion_lon` y
            // con `direcciones_clientes`, que es como el esquema guarda coordenadas. Google las
            // llama `lng`; la traducción es cosa de quien lee la respuesta, no de la tabla.
            $tabla->double('lat')->nullable();
            $tabla->double('lon')->nullable();

            $tabla->string('place_id')->nullable();

            $tabla->timestampsTz();

            // ⚠️ **Sin `softDeletes`, y no por olvido.** Hoy nada borra una parada: se escriben
            // con el pedido y se leen. El día que se pueda sacar un punto de un recorrido ya
            // armado habrá que decidir si esa parada se borra o se archiva, y para entonces va
            // a ser una columna nullable más. Elegirlo ahora, en una tabla vacía y sin esa
            // pantalla escrita, sería adivinar.
        });

        // Dos paradas no pueden ocupar el mismo lugar del recorrido. Es también lo que hace que
        // reescribir los extremos de un pedido sea un upsert y no un duplicado.
        DB::statement('CREATE UNIQUE INDEX paradas_una_por_orden_en_el_pedido ON paradas_pedidos (pedido_id, orden)');

        // El recorrido empieza en 1. `unsignedSmallInteger` ya impide negativos pero deja pasar
        // el 0, que con la convención de arriba sería un origen fantasma.
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_orden_check CHECK (orden >= 1)');

        // Una coordenada fuera del planeta es un error de quien escribe, no un dato.
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_lat_check CHECK (lat BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_lon_check CHECK (lon BETWEEN -180 AND 180)');

        // Media coordenada no es un punto.
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_coordenadas_check CHECK ((lat IS NULL) = (lon IS NULL))');

        /*
        | Un `place_id` sin coordenadas es la mitad inútil: no se puede ubicar en un mapa y
        | entraría a la tabla como si sirviera.
        |
        | ⚠️ Al revés sí vale, y tiene que valer. Un par de coordenadas solo ya es un punto al
        | que se puede ir y por el que se puede rutear —`Ubicacion::comoParametro()` cae a
        | ellas—, y la API de integración manda justamente eso: cuando el consumidor da
        | coordenadas, `GoogleMaps::geocodificarCoordenadas()` descarta a propósito el
        | `place_id` que Google encontró cerca, porque el consumidor pidió ESE punto y no otro.
        | Exigir los tres juntos tiraría esas coordenadas.
        |
        | La regla también está en `ParadaPedido::ponerElPunto()`, que es por donde pasan los
        | tres caminos que escriben pedidos. Acá abajo está para que siga siendo cierta el día
        | que alguien escriba por otro lado.
        */
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_place_id_con_punto_check CHECK (place_id IS NULL OR lat IS NOT NULL)');

        // Ni la calle ni la localidad ni el place_id pueden ser espacios: nullable no alcanza,
        // porque '' y '   ' lo pasan. Es el mismo criterio de `direcciones_clientes`.
        foreach (['calle_altura', 'localidad', 'place_id'] as $columna) {
            DB::statement("ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_{$columna}_vacio_check CHECK ({$columna} IS NULL OR btrim({$columna}) <> '')");
        }

        // Y que la fila diga algo: o la dirección desarmada, o un punto. Una parada sin ninguno
        // de los dos no se distingue de no tener parada, y es justo lo que pasa cuando la API de
        // integración cotiza y Google no contesta: ahí no se escribe fila.
        DB::statement('ALTER TABLE paradas_pedidos ADD CONSTRAINT paradas_pedidos_no_vacia_check CHECK (calle_altura IS NOT NULL OR lat IS NOT NULL)');

        /*
        | ⚠️ **El índice que necesita «recientes» de 4/8 no está acá, a propósito.** La consulta
        | es «los últimos puntos con `place_id` de los pedidos de este cliente», y pasa por un
        | join: `pedidos` filtrado por `cliente_id` —que ya tiene índice— contra esta tabla por
        | `pedido_id`, que lo tiene por el único de arriba. Cuál es el índice que falta depende
        | de si el plan termina agrupando por `place_id` o recorriendo hacia atrás, y eso se ve
        | con la consulta escrita y un EXPLAIN delante.
        |
        | Se puede dejar para 4/8 sin costo porque esta tabla nace vacía: agregarle un índice
        | después no recorre nada. Es distinto de `pedidos`, donde cualquier índice nuevo es una
        | conversación sobre 959.973 filas en la tabla más caliente del sistema.
        */
    }

    public function down(): void
    {
        Schema::dropIfExists('paradas_pedidos');
    }
};
