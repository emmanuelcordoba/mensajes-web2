<?php

namespace App\Http\Controllers\Api\CadeteApp\V1;

use App\Http\Requests\Api\CadeteApp\V1\ReportarErrorRequest;
use App\Models\ErrorLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;

/**
 * Lo que una app reporta cuando algo le falló en el teléfono.
 *
 * ⚠️ **Esta ruta la comparten la app del cadete y la de clientes**, igual que las dos de la
 * contraseña, y por eso vive acá con una nota en vez de duplicarse. En el sistema viejo
 * está en `Api\ErrorLogController`, afuera de los cuatro consumidores, justamente porque no
 * es de uno solo.
 *
 * ⚠️ **No es lo mismo que la pantalla de Fallas.** Esa lee lo que Telescope guarda, que son
 * los pedidos que el SERVIDOR contestó mal —ver `FallasDeLaApi`—. Esto es lo que se rompió
 * del otro lado: un `TypeError` en una pantalla, una respuesta que la app no supo leer, un
 * mapa que no cargó. Son las dos mitades de la misma pregunta y ninguna reemplaza a la
 * otra: un error de JavaScript no deja ninguna huella en el servidor.
 *
 * ⚠️ **Es pública y escribe, como la postulación.** Va sin `auth:sanctum` porque la mitad de
 * los errores que interesan pasan justo cuando no hay sesión: el login que falla, el token
 * vencido, el arranque que no levanta. Exigir token sería no enterarse nunca de esos. Lo
 * que sí hace es quedarse con la cuenta cuando el token viene y vale.
 *
 * ⚠️ **Tiene su propio balde de pedidos.** Una app en un bucle de errores manda reportes a
 * la velocidad del bucle, y sin un tope aparte se comería los 120 por minuto que ese mismo
 * teléfono necesita para trabajar. Es exactamente lo que pasó con las ubicaciones del móvil
 * 1716; el número y el porqué están en `AppServiceProvider::configureRateLimiting()`.
 */
class ErrorLogController extends ControladorDeLaApp
{
    /**
     * Guardar el reporte.
     *
     * ⚠️ **Si la escritura falla, falla y se ve.** El sistema viejo la envuelve en un
     * try/catch que contesta `{ok: false}` con un **200**: la app no se entera —tampoco
     * mira la respuesta— y el error de verdad queda en un `Log::error` que nadie abre. O
     * sea que la telemetría se podía estar perdiendo entera sin que nada lo dijera, que es
     * la misma forma en que esta ruta estuvo faltando acá sin que se notara. Dejando que la
     * excepción salga, Telescope la registra y aparece en la pantalla de Fallas.
     */
    public function store(ReportarErrorRequest $request): JsonResponse
    {
        $cuenta = $this->laCuentaDelToken();

        ErrorLog::query()->create([
            // `unknown` es lo que pone el sistema viejo cuando la app no se identifica.
            'source' => $request->input('source') ?? ErrorLog::DESCONOCIDA,
            'context' => $request->string('context')->value(),
            'message' => $request->input('message'),
            'extra' => $this->extraParaGuardar($request->input('extra')),
            'platform' => $request->string('platform')->value(),
            'app_version' => $request->string('app_version')->value(),
            'user_id' => $cuenta?->id,
            'user_email' => $cuenta?->email,
        ]);

        // ⚠️ El sistema viejo devuelve además el `id` de la fila. No se porta: ninguna de
        // las dos apps mira esta respuesta —las dos hacen `next: () => console.log(...)`—,
        // y un id de una tabla interna no tiene por qué viajar a un teléfono.
        return response()->json(['ok' => true], 201);
    }

    /**
     * La cuenta, si vino un token y todavía sirve.
     *
     * ⚠️ **Un token inválido o vencido NO es un error acá.** Es, de hecho, uno de los casos
     * que más interesa que lleguen: la app reportando que se quedó sin sesión. El reporte se
     * guarda igual, sin cuenta.
     */
    protected function laCuentaDelToken(): ?User
    {
        $cuenta = auth('sanctum')->user();

        return $cuenta instanceof User ? $cuenta : null;
    }

    /**
     * El contexto extra, listo para una columna de texto.
     *
     * ⚠️ **Se codifica acá y no con un cast del modelo**, que es lo que hacía el modelo
     * viejo. Lo que mandan las apps no siempre es JSON válido ni siempre es un objeto, y un
     * cast que falla al LEER convierte un error ajeno en un error propio justo en la tabla
     * que existe para no perder errores. El porqué entero está en `App\Models\ErrorLog`.
     *
     * ⚠️ Lo que no entra se descarta y el resto del reporte se guarda igual: perder el
     * contexto es molesto, perder el reporte es peor.
     */
    protected function extraParaGuardar(mixed $extra): ?string
    {
        if ($extra === null) {
            return null;
        }

        // Ya viene como texto: se guarda tal cual, sin envolverlo en comillas.
        $texto = is_string($extra) ? $extra : json_encode($extra);

        if ($texto === false || mb_strlen($texto) > ReportarErrorRequest::LARGO_MAXIMO_DE_EXTRA) {
            return null;
        }

        return $texto;
    }
}
