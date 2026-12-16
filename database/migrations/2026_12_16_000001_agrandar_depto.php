<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Agranda el depto de 10 a 50 caracteres.
 *
 * ⚠️ **«Torre 2 - 3B» no entraba.** Diez caracteres alcanzan para «3B» y para poco más: un
 * depto con torre, un «fondo, casa 2», un «oficina 404 ala norte» quedaban cortados en el
 * teclado, sin ningún aviso, y el cadete llegaba con media dirección.
 *
 * Son las dos tablas que guardan deptos: las paradas de un pedido y las direcciones que el
 * cliente tiene guardadas. Comparten el formato y se migran juntas.
 *
 * ⚠️ **`direcciones_clientes.depto` es parte de un índice único** —(cliente, place_id,
 * depto)—, porque la misma torre con distinto depto son dos direcciones. Agrandar la columna
 * no lo toca: el índice sigue siendo sobre los mismos tres campos, y los valores que ya
 * están siguen siendo únicos entre ellos. Lo que cambia es que de ahora en más dos deptos
 * que antes se truncaban al mismo texto dejan de chocar.
 *
 * ⚠️ **Es un ensanche, así que no hay riesgo de recorte al aplicarla.** La vuelta atrás sí
 * lo tiene: si para entonces hay deptos de más de 10 caracteres, PostgreSQL rechaza el
 * `down()` en vez de truncarlos. Es lo correcto —perder texto de direcciones en silencio
 * sería peor—, pero quiere decir que revertir esta migración puede fallar a propósito.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('paradas_pedidos', function (Blueprint $tabla) {
            $tabla->string('depto', 50)->nullable()->change();
        });

        Schema::table('direcciones_clientes', function (Blueprint $tabla) {
            $tabla->string('depto', 50)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('paradas_pedidos', function (Blueprint $tabla) {
            $tabla->string('depto', 10)->nullable()->change();
        });

        Schema::table('direcciones_clientes', function (Blueprint $tabla) {
            $tabla->string('depto', 10)->nullable()->change();
        });
    }
};
