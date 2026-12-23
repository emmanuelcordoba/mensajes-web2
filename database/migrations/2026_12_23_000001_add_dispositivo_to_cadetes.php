<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desde qué teléfono trabaja cada cadete.
 *
 * ⚠️ **Una fila por cadete, un solo dispositivo**, que es lo que el sistema ya asumía sin
 * decirlo: `cadetes.fcm_token` es una sola columna, así que entrar en otro teléfono ya
 * dejaba al anterior sin avisos de pedidos. Lo que faltaba era registrar cuál es, y cerrar
 * la sesión del que queda afuera.
 *
 * ⚠️ **Todo esto lo escribe el cliente, así que no prueba nada.** Un APK modificado manda
 * lo que quiera. Sirve para soporte, para el inventario de teléfonos y para saber cuántos
 * cadetes ya actualizaron; no para acusar a nadie.
 *
 * ⚠️ **`dispositivo_user_agent` guarda la cadena cruda además de lo parseado, y hace
 * falta.** Hoy el User-Agent es el de Java —`Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E
 * Build/CP2A.260605.016)`— porque la app tiene `CapacitorHttp.enabled: true`, que es parte
 * del arreglo de la ubicación en segundo plano. El día que alguien toque esa opción el UA
 * pasa a la forma del WebView y el parser se queda mudo: con la cadena cruda guardada, eso
 * se ve y se arregla sin esperar al próximo release de la app.
 *
 * Todo nullable: el día del despliegue no hay un solo teléfono registrado, y un cadete que
 * no volvió a entrar nunca queda en null para siempre. Null es «no sabemos», que es una
 * respuesta y no un valor de relleno.
 *
 * Lo que NO se guarda: IMEI, número de serie ni MAC. Android los bloquea desde la 10, son
 * dato sensible de verdad y no aportan nada. Y la IP del login tampoco, porque hoy la elige
 * el que llama (ver la tarjeta de `trustProxies`): guardarla sería guardar un campo que
 * parece evidencia sin serlo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cadetes', function (Blueprint $tabla): void {
            // `SM-A556E`. 100 por las marcas que ponen el nombre comercial entero.
            $tabla->string('dispositivo_modelo', 100)->nullable()->after('fcm_token');

            // `Android 17`, o `iOS 17.0` el día que haya iPhone.
            $tabla->string('dispositivo_sistema', 60)->nullable()->after('dispositivo_modelo');

            // La cadena tal cual vino, recortada. Los UA de WebView pasan los 200.
            $tabla->string('dispositivo_user_agent', 500)->nullable()->after('dispositivo_sistema');

            // ⚠️ El mismo largo que `App\Support\VersionDeLaApp::LARGO_MAXIMO`, que ya
            // recorta la cabecera antes de que llegue acá.
            $tabla->string('version_app', 20)->nullable()->after('dispositivo_user_agent');

            /*
            | ⚠️ **«Primero» es de ESTE teléfono, no del cadete.** Cuando el modelo o el
            | sistema cambian, el servicio lo reinicia: si se quedara con la fecha del
            | teléfono anterior diría que el aparato nuevo está hace ocho meses. Es el dato
            | que contesta «¿hace cuánto que trabaja con este teléfono?», que es lo que se
            | pregunta cuando alguien llama a soporte.
            */
            $tabla->timestampTz('dispositivo_visto_primero_at')->nullable()->after('version_app');
            $tabla->timestampTz('dispositivo_visto_ultimo_at')->nullable()->after('dispositivo_visto_primero_at');
        });
    }

    public function down(): void
    {
        Schema::table('cadetes', function (Blueprint $tabla): void {
            $tabla->dropColumn([
                'dispositivo_modelo',
                'dispositivo_sistema',
                'dispositivo_user_agent',
                'version_app',
                'dispositivo_visto_primero_at',
                'dispositivo_visto_ultimo_at',
            ]);
        });
    }
};
