<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Si la última posición del cadete la informó una app de ubicación simulada.
 *
 * El plugin de ubicación de la app ya entrega el dato en cada posición —es
 * `location.isFromMockProvider()` de Android— y hasta ahora se tiraba. Un cadete con
 * Lockito o similar puede reportar que está en el centro desde la casa, y el sistema tenía
 * la señal para notarlo en la mano.
 *
 * ⚠️ **Nullable a propósito, y los tres valores quieren decir cosas distintas**: NULL es
 * «la app no lo informó» —toda versión anterior a la que empiece a mandarlo, que son todos
 * los teléfonos el día que esto se despliega—, `false` es «la app dijo que la posición es
 * real» y `true` es «la app dijo que es simulada». Con un `NOT NULL DEFAULT false` los dos
 * primeros casos serían el mismo, y un teléfono viejo parecería estar afirmando algo.
 *
 * ⚠️ Esto cubre el camino FÁCIL de falsear la ubicación. El otro —modificar el APK para que
 * mienta— lo cubre la protección de Play, y ahí el campo llegaría en `false`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cadetes', function (Blueprint $tabla): void {
            $tabla->boolean('ubicacion_simulada')->nullable()->after('ubicacion_actualizada_en');
        });
    }

    public function down(): void
    {
        Schema::table('cadetes', function (Blueprint $tabla): void {
            $tabla->dropColumn('ubicacion_simulada');
        });
    }
};
