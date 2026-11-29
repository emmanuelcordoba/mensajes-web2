<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La referencia con la que un tercero nombra a su propio pedido.
 *
 * Es lo que hace que un reintento no duplique. ⚠️ **Medido el 2026-11-26: dos `POST
 * /api/clientesapi/pedidos` idénticos seguidos creaban dos pedidos.** Y no es teórico: el alta
 * hace hasta tres llamadas a Google —dos geocodificaciones y una ruta—, cada una con hasta
 * `GoogleMaps::SEGUNDOS_DE_ESPERA = 5` de espera, así que el endpoint puede tardar unos quince
 * segundos. Cualquier cliente HTTP con un timeout de diez corta y reintenta, y el reintento
 * creaba otro pedido: **un cadete saliendo dos veces al mismo lugar y dos viajes cobrados**.
 *
 * ⚠️ **La unicidad va acá y no sólo en el código.** Un `SELECT` previo no alcanza para el caso
 * que de verdad importa: cuando el cliente reintenta porque se le venció el timeout, el alta
 * original **todavía está corriendo**, así que las dos peticiones consultan antes de que
 * cualquiera haya insertado y las dos pasan. Eso lo resuelve el índice.
 *
 * ⚠️ **Parcial sobre `referencia_externa IS NOT NULL`**, y es lo que hace que el campo pueda
 * ser opcional: sin eso habría que razonar sobre si PostgreSQL considera iguales dos NULL
 * —por omisión no, y hay un índice hermano en `direcciones_clientes` que necesita justamente
 * lo contrario y lo pide con `NULLS NOT DISTINCT`—. Dejando afuera las filas sin referencia la
 * pregunta no se hace, y el índice sólo pesa lo que pesan los pedidos que traen una. Hoy, de
 * 971.357 pedidos, ninguno.
 *
 * ⚠️ **Y parcial sobre `deleted_at IS NULL`, con una consecuencia que conviene tener escrita:
 * un pedido cancelado libera su referencia.** En esta tabla los cancelados y los rechazados
 * viven sólo como borrado lógico —56.811 filas—, así que incluirlos en el índice significaría
 * que un tercero no puede volver a usar la referencia de un pedido que se canceló. Peor: la
 * búsqueda del alta no ve los borrados, así que chocaría con el índice y no encontraría nada
 * que devolver. Que se libere es lo que uno quiere; el reintento que importa llega a los
 * segundos, no después de una cancelación.
 *
 * ⚠️ **Por cuenta y no global.** Dos terceros distintos pueden llamar «1» a su primer pedido
 * sin pisarse, y una referencia ajena no revela nada. Es el mismo criterio con el que el
 * cursor de la app resuelve sólo entre los pedidos de ese cliente.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $tabla): void {
            // ⚠️ 64 caracteres: entra un UUID —36— y sobra para un «ORD-2026-000123». Agregar
            // una columna nullable a una tabla de un millón de filas no la reescribe, así que
            // esto es instantáneo; el índice de abajo es lo que toma el lock.
            $tabla->string('referencia_externa', 64)->nullable()->after('plataforma_origen');
        });

        // Ni espacios ni vacío: la columna nullable no alcanza, porque '' y '   ' la pasan y
        // serían una referencia que no identifica nada pero sí ocupa lugar en el índice.
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT pedidos_referencia_externa_check CHECK (referencia_externa IS NULL OR btrim(referencia_externa) <> '')");

        /*
        | ⚠️ **NO lleva `CONCURRENTLY`**, por lo mismo que `idx_pedidos_cliente_fecha`: una
        | migración de Laravel corre en una transacción y PostgreSQL no admite
        | `CREATE INDEX CONCURRENTLY` ahí adentro. Acá además casi no duele: el índice es
        | parcial sobre las filas con referencia, y hoy no hay ninguna, así que se construye
        | vacío. Igual es `IF NOT EXISTS` para poder crearlo a mano antes de desplegar.
        */
        DB::statement(
            'CREATE UNIQUE INDEX IF NOT EXISTS pedidos_referencia_externa_por_cuenta ON pedidos '
            .'(user_id, referencia_externa) WHERE referencia_externa IS NOT NULL AND deleted_at IS NULL'
        );
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS pedidos_referencia_externa_por_cuenta');
        DB::statement('ALTER TABLE pedidos DROP CONSTRAINT IF EXISTS pedidos_referencia_externa_check');

        Schema::table('pedidos', function (Blueprint $tabla): void {
            $tabla->dropColumn('referencia_externa');
        });
    }
};
