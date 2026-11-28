<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `users.cliente_restringido_id` pasa a llamarse `cliente_asignado_id`.
 *
 * La columna es el cliente al que una cuenta del panel está atada, y hasta hoy el único rol
 * que la usaba era `restringido` —un comercio que entra a ver sus propios pedidos, PANEL-3—,
 * así que el nombre decía el caso en lugar de decir la cosa. Desde API 5/7 la usa también
 * `cliente_api`, con otra consecuencia: ahí es **a quién se le factura** lo que ese tercero
 * carga por la API. Una columna con dos significados y un nombre que sólo nombra uno es una
 * trampa para el que la lea después.
 *
 * ⚠️ **Se renombra en lugar de agregar una columna nueva, y eso es lo importante.**
 * `users.cliente_asignado_id → clientes → users` es **el único ciclo del esquema**, y el ETL
 * tiene una clase entera para resolverlo (`Etl\NudoCircular`): carga `users` con la columna en
 * null, carga `clientes`, y vuelve con un UPDATE. Una segunda clave foránea de `users` a
 * `clientes` sería un segundo ciclo y habría que enseñarle a manejar dos. Renombrar no cambia
 * el grafo: la misma clave, otro nombre.
 *
 * ⚠️ **Y no se llama `cliente_id`, aunque sea el nombre obvio.** `User::cliente()` ya existe y
 * es el `hasOne` del cliente de la app que cuelga de esta cuenta —ahí la clave foránea vive en
 * `clientes.user_id`, al revés que acá—. Con la columna llamada `cliente_id`, cualquiera que
 * leyera `User::cliente()` daría por sentado que usa esa columna, y no la usa. Son dos
 * vínculos distintos a la misma tabla y necesitan dos nombres.
 *
 * ⚠️ **Las migraciones viejas no se tocaron.** La columna sigue naciendo con el nombre viejo y
 * la renombra esto, así que una base recién creada pasa exactamente por donde pasó producción.
 * Editar la migración original y además renombrar acá dejaría a la base nueva intentando
 * renombrar algo que ya se llama distinto.
 */
return new class extends Migration
{
    public function up(): void
    {
        /*
        | ⚠️ Un `RENAME COLUMN` en PostgreSQL es sólo catálogo: no reescribe la tabla ni toca
        | los datos, así que sobre `users` es instantáneo.
        |
        | ⚠️ **El índice y la clave foránea se renombran también**, y no es cosmética: sus
        | nombres los eligió Laravel a partir del nombre de la columna, así que un
        | `users_cliente_restringido_id_foreign` sobre una columna que ya no se llama así es
        | justo el rastro que hace dudar de si la migración corrió. `ALTER ... RENAME` falla si
        | el nombre no existe, de ahí el `DO` con la comprobación: una base que se creó después
        | de este cambio podría tener otros nombres.
        */
        DB::statement('ALTER TABLE users RENAME COLUMN cliente_restringido_id TO cliente_asignado_id');

        self::renombrarSiExiste('users_cliente_restringido_id_index', 'users_cliente_asignado_id_index');

        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM pg_constraint
                    WHERE conname = 'users_cliente_restringido_id_foreign'
                ) THEN
                    ALTER TABLE users
                        RENAME CONSTRAINT users_cliente_restringido_id_foreign
                        TO users_cliente_asignado_id_foreign;
                END IF;
            END $$;
        SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE users RENAME COLUMN cliente_asignado_id TO cliente_restringido_id');

        self::renombrarSiExiste('users_cliente_asignado_id_index', 'users_cliente_restringido_id_index');

        DB::statement(<<<'SQL'
            DO $$
            BEGIN
                IF EXISTS (
                    SELECT 1 FROM pg_constraint
                    WHERE conname = 'users_cliente_asignado_id_foreign'
                ) THEN
                    ALTER TABLE users
                        RENAME CONSTRAINT users_cliente_asignado_id_foreign
                        TO users_cliente_restringido_id_foreign;
                END IF;
            END $$;
        SQL);
    }

    protected static function renombrarSiExiste(string $de, string $a): void
    {
        DB::statement(
            'DO $$ BEGIN IF EXISTS (SELECT 1 FROM pg_class WHERE relname = '
            .DB::getPdo()->quote($de)
            .') THEN ALTER INDEX '.$de.' RENAME TO '.$a.'; END IF; END $$;'
        );
    }
};
