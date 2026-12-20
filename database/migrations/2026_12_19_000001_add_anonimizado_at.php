<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuándo se borraron los datos de un cliente o de una cuenta sin sacarles la fila.
 *
 * ⚠️ **Es la diferencia entre «no existe» y «ya no se sabe quién era».** Un cliente con
 * pedidos no se puede borrar —la clave foránea lo frena, y los pedidos son historia que
 * la liquidación de los cadetes lee—, así que el borrado de sus datos lo deja en su
 * lugar con los campos vaciados. Sin esta columna, esa fila sería indistinguible de un
 * cliente que alguien cargó mal, y no habría cómo contestar «¿cuándo se borró?».
 *
 * `deleted_at` no alcanza: dice que está dado de baja, que es reversible y pasa todo el
 * tiempo. Esto dice que sus datos ya no están, y no se deshace.
 *
 * Nullable y sin índice: son las dos tablas chicas al lado de `pedidos`, y la consulta
 * que las filtra es la del listado de /admin, que ya pagina.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $tabla) {
            $tabla->timestampTz('anonimizado_at')->nullable()->after('deleted_at');
        });

        Schema::table('users', function (Blueprint $tabla) {
            $tabla->timestampTz('anonimizada_at')->nullable()->after('deleted_at');
        });
    }

    public function down(): void
    {
        Schema::table('clientes', function (Blueprint $tabla) {
            $tabla->dropColumn('anonimizado_at');
        });

        Schema::table('users', function (Blueprint $tabla) {
            $tabla->dropColumn('anonimizada_at');
        });
    }
};
