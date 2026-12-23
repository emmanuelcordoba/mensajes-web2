<?php

namespace App\Services;

use App\Models\Cadete;
use App\Models\User;
use App\Support\DispositivoDelUserAgent;
use App\Support\VersionDeLaApp;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Anotar desde qué teléfono trabaja el cadete, y dejarle una sola sesión.
 *
 * Las dos mitades de «un dispositivo por cadete». La primera contesta preguntas que hoy no
 * se pueden contestar desde la web —qué versión corre cada teléfono, qué Android, qué
 * modelo—; la segunda arregla el medio-estado que había: `cadetes.fcm_token` es una sola
 * columna, así que entrar en otro teléfono ya dejaba al anterior sin avisos de pedidos,
 * pero con la sesión viva, trabajando y mandando ubicación.
 *
 * ⚠️ **Nada de esto prueba nada.** Lo escribe el teléfono. Un APK modificado manda el
 * modelo que se le antoje. Es inventario y soporte, no evidencia.
 */
class DispositivoDelCadete
{
    /** Con qué nombre quedan las sesiones que emite la app. */
    public const NOMBRE_DEL_TOKEN = 'app-cadetes';

    /**
     * Dejar anotado el teléfono en el modelo, SIN guardar.
     *
     * ⚠️ **No guarda a propósito, y ahí está todo el costo de esta función: cero.** El
     * lugar donde más conviene anotar la versión es el POST de ubicación, que es el pedido
     * más frecuente del sistema —hasta 120 por minuto por cadete— y que ya hace su propio
     * `save()` con las tres columnas de la posición. Escribiendo sobre el mismo modelo
     * antes de ese save, esto no agrega ni una consulta. Un `save()` acá adentro las
     * duplicaría todas.
     */
    public static function anotar(Cadete $cadete, Request $peticion): void
    {
        $dispositivo = DispositivoDelUserAgent::de($peticion->userAgent());
        $ahora = Carbon::now();

        /*
        | ⚠️ **El modelo y el sistema sólo se pisan cuando el parser entendió algo.** Un
        | pedido sin User-Agent —o con uno que no se parece a nada— no tiene por qué borrar
        | del panel el teléfono que ya sabíamos. Lo que sí se guarda siempre es la cadena
        | cruda, que es la única verdad de lo que llegó: si el parser se quedó mudo porque
        | cambió la forma del UA, se ve ahí.
        */
        if ($dispositivo->conocido()) {
            if ($dispositivo->huella() !== self::huellaGuardada($cadete)) {
                // Teléfono distinto: «primero» vuelve a empezar. Si se quedara con la fecha
                // del anterior, el aparato recién estrenado figuraría desde hace meses.
                $cadete->dispositivo_visto_primero_at = $ahora;
            }

            $cadete->dispositivo_modelo = $dispositivo->modelo;
            $cadete->dispositivo_sistema = $dispositivo->sistema;
        }

        if ($dispositivo->crudo !== null) {
            $cadete->dispositivo_user_agent = $dispositivo->crudo;
        }

        $version = VersionDeLaApp::de($peticion);

        // ⚠️ Null es «esta app no manda la cabecera», o sea una versión anterior a la
        // 2.3.14, y eso ya es una respuesta: no se pisa con null lo que una versión nueva
        // informó antes, porque el teléfono no se desactualiza solo.
        if ($version !== null) {
            $cadete->version_app = $version;
        }

        // Primera vez que vemos este cadete, con parser o sin él.
        $cadete->dispositivo_visto_primero_at ??= $ahora;
        $cadete->dispositivo_visto_ultimo_at = $ahora;
    }

    /**
     * Anotar el teléfono y guardarlo. Para el login, que no guarda el cadete por otra cosa.
     */
    public static function anotarYGuardar(Cadete $cadete, Request $peticion): void
    {
        self::anotar($cadete, $peticion);
        $cadete->save();
    }

    /**
     * Dejar viva una sola sesión de la app: la que se está por emitir.
     *
     * ⚠️ **Se llama ANTES de emitir el token nuevo, y el orden no es un detalle**: al revés
     * se borra el recién creado y el cadete queda con un token que el servidor ya no conoce,
     * o sea sin poder trabajar desde ningún teléfono.
     *
     * ⚠️ **Esto deja al teléfono anterior con 401 y sin una explicación decente.** Las
     * versiones publicadas no saben decir «entraste en otro teléfono»: van a mostrar su
     * error genérico o a mandar al login, y si ese cadete tenía un pedido encima lo pierde
     * de la pantalla. Es el precio de la regla, y está decidido a sabiendas (tarjeta del
     * 2026-12-17). Mostrar un mensaje que se entienda necesita un release de la app.
     *
     * ⚠️ Sólo los tokens de ESTA app. Una misma cuenta puede ser además de un cliente —son
     * 6 de 7.316— y cerrarle la sesión de la app de clientes al entrar como cadete sería
     * sacarla de una app que no tiene nada que ver con esta regla.
     *
     * @return int cuántas se cerraron
     */
    public static function dejarUnaSolaSesion(User $cuenta): int
    {
        $cerradas = $cuenta->tokens()
            ->where('name', self::NOMBRE_DEL_TOKEN)
            ->delete();

        if ($cerradas > 0) {
            // Queda escrito porque es lo que después explica el 401 del otro teléfono: sin
            // esto, «se me cerró la sesión sola» no tiene con qué contestarse.
            Log::warning('Sesión anterior del cadete cerrada por ingreso en otro teléfono', [
                'cuenta_id' => $cuenta->getKey(),
                'movil' => $cuenta->cadete?->numero_movil,
                'sesiones_cerradas' => $cerradas,
            ]);
        }

        return $cerradas;
    }

    /** Qué aparato decía la fila, para comparar contra el que acaba de llegar. */
    private static function huellaGuardada(Cadete $cadete): string
    {
        return ($cadete->dispositivo_modelo ?? '?').'|'.($cadete->dispositivo_sistema ?? '?');
    }
}
