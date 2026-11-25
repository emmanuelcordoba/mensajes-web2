<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Las direcciones que el cliente se guarda para no volver a tipearlas.
     *
     * Hoy un cliente tiene UNA dirección, en `clientes.direccion`, y es texto libre: sin
     * localidad, sin coordenadas y sin `place_id`. Por eso el alta de pedidos no la usa —para
     * cotizar necesita un `placeId`— y cada pedido se escribe de cero, incluso el que la misma
     * persona hace todas las semanas al mismo lugar.
     *
     * ⚠️ **`clientes.direccion` no se toca y sigue siendo la que ve el panel.** Es `required`,
     * la busca `ClienteController::CAMPOS_DE_BUSQUEDA`, la edita Filament y la pide
     * `AsignarCadeteRequest`. Esta tabla es aditiva; mantener las dos en sincronía es trabajo
     * de la API que las escribe, no del esquema.
     *
     * ## Acá sólo entran direcciones verificadas, y la columna lo impide
     *
     * `localidad`, `lat`, `lon` y `place_id` son **NOT NULL** a propósito. Una dirección sin
     * coordenadas no sirve para lo único que esta tabla existe —cotizar y rutear sin volver a
     * preguntarle a Google— y la app no tendría cómo distinguirla de una buena: la mostraría
     * en la lista, el cliente la elegiría y el alta la rechazaría tres pantallas después.
     *
     * Por eso esta migración **no hace backfill**. Convertir las 11.057 `clientes.direccion`
     * que ya existen en filas de acá habría llenado la tabla de direcciones que nunca fueron
     * validadas, y geocodificarlas sería pagar una llamada por cliente para adivinar sobre un
     * texto ambiguo. El dato viejo se usa como **sugerencia** en la app, para que el cliente
     * confirme su dirección con un toque y recién entonces se guarde.
     *
     * ## El `place_id` no es decorativo
     *
     * Es con lo que se rutea. Un `place_id` de un comercio conoce su acceso; un par de
     * coordenadas se engancha al segmento de calle más cercano, y la misma dirección puede dar
     * una ruta —y un precio— distinto según cómo se la pida. Ver `Ubicacion::comoParametro()`.
     *
     * ## Los largos salen de las columnas que ya existen
     *
     * `calle_altura` 40, `depto` 10 y `localidad` 30 son los de `CrearPedidoRequest`, para que
     * una dirección guardada SIEMPRE entre en un pedido. Si alguna vez se agrandan, se
     * agrandan los dos lados juntos. `provincia` no viaja en el pedido y toma el mismo largo
     * que la localidad.
     */
    public function up(): void
    {
        Schema::create('direcciones_clientes', function (Blueprint $tabla): void {
            $tabla->id();
            $tabla->foreignId('cliente_id')->index()->constrained('clientes');

            /** Cómo le dice el cliente: «Local», «Depósito», «Casa de mamá». */
            $tabla->string('etiqueta', 30)->nullable();

            $tabla->string('calle_altura', 40);
            $tabla->string('depto', 10)->nullable();
            $tabla->string('localidad', 30);

            // ⚠️ La provincia se guarda aunque el pedido no la use, porque el criterio de
            // cobertura son LAS DOS: provincia exacta Y localidad en la lista
            // (`Ubicacion::estaEnCobertura()`). Sin esta columna, revisar después si una
            // dirección guardada sigue estando dentro del área sería un criterio más flojo
            // que el que se aplicó al guardarla.
            $tabla->string('provincia', 30);

            // `double` y `lon` para que coincida con `cadetes.ubicacion_lat` / `ubicacion_lon`,
            // que es como el esquema guarda coordenadas. Google las llama `lng`; la traducción
            // es cosa de quien lee la respuesta, no de la tabla.
            $tabla->double('lat');
            $tabla->double('lon');

            $tabla->string('place_id');

            $tabla->boolean('principal')->default(false);

            $tabla->timestampsTz();
            $tabla->softDeletesTz();
        });

        // Una sola principal por cliente, y que una borrada no bloquee a la siguiente. El
        // índice parcial es el mismo recurso que usa COB-1 para un descuento por pedido.
        DB::statement('CREATE UNIQUE INDEX direcciones_una_principal_por_cliente ON direcciones_clientes (cliente_id) WHERE principal AND deleted_at IS NULL');

        // La misma dirección guardada dos veces es ruido en una lista que tiene tope de 10.
        //
        // ⚠️ El `depto` entra en la clave, y no es un detalle: dos oficinas de la misma torre
        // comparten el `place_id` de Google y son dos direcciones distintas para el cliente.
        // `NULLS NOT DISTINCT` hace que dos filas sin depto sí choquen, que es lo que se
        // quiere: sin eso, PostgreSQL considera cada NULL diferente y el índice no serviría
        // justamente en el caso más común.
        DB::statement('CREATE UNIQUE INDEX direcciones_sin_repetir_por_cliente ON direcciones_clientes (cliente_id, place_id, depto) NULLS NOT DISTINCT WHERE deleted_at IS NULL');

        // Una coordenada fuera del planeta es un error de quien escribe, no un dato.
        DB::statement('ALTER TABLE direcciones_clientes ADD CONSTRAINT direcciones_clientes_lat_check CHECK (lat BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE direcciones_clientes ADD CONSTRAINT direcciones_clientes_lon_check CHECK (lon BETWEEN -180 AND 180)');

        // Ni la calle ni la localidad ni el place_id pueden ser espacios: la columna NOT NULL
        // no alcanza, porque '' y '   ' la pasan.
        foreach (['calle_altura', 'localidad', 'provincia', 'place_id'] as $columna) {
            DB::statement("ALTER TABLE direcciones_clientes ADD CONSTRAINT direcciones_clientes_{$columna}_check CHECK (btrim({$columna}) <> '')");
        }

        // ⚠️ **El tope de 10 por cliente NO está acá, y no por olvido.** Un CHECK no puede
        // contar filas, y un trigger que las cuente da una garantía falsa: con dos inserciones
        // concurrentes bajo READ COMMITTED ninguna ve la fila de la otra y las dos pasan.
        // Sostenerlo de verdad pediría serializar las escrituras por cliente, que es mucho
        // precio para una regla de producto que puede cambiar la semana que viene. Se hace
        // cumplir en la API, con `DireccionCliente::MAXIMO_POR_CLIENTE`.
    }

    public function down(): void
    {
        Schema::dropIfExists('direcciones_clientes');
    }
};
