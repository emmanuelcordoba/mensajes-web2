<?php

namespace App\Http\Requests\Api\CadeteApp\V1;

/**
 * Lo que una de las dos apps manda cuando algo le falló.
 *
 * ⚠️ **Los seis campos son los que mandan las apps publicadas**, leídos de sus
 * `error-report.service.ts`: las dos arman el mismo cuerpo. Los largos salen de las
 * columnas de `error_logs`, no del validador viejo, que pedía `context` de hasta 100
 * cuando la columna acepta 255.
 *
 * ⚠️ **`timestamp` llega y se ignora.** Las dos apps lo mandan —`new Date().toISOString()`,
 * la hora del teléfono— y el sistema viejo tampoco lo guardaba: la fecha que vale es
 * `created_at`, la del servidor. La del teléfono puede estar corrida años si alguien tiene
 * mal el reloj, y entonces el reporte aparece ordenado en cualquier lado.
 *
 * ⚠️ **`platform` y `app_version` son obligatorios y `message` no.** Parece al revés, pero
 * es lo correcto: las dos primeras las arma la app sola y siempre vienen, mientras que el
 * mensaje depende de qué se rompió y un error sin `message` es un caso real —un
 * `HttpErrorResponse`, por ejemplo—. Rechazar el reporte por eso sería perder justo el que
 * más raro es.
 */
class ReportarErrorRequest extends PeticionDeLaApp
{
    /**
     * Cuánto texto se acepta en `extra`.
     *
     * ⚠️ El número es el del sistema viejo, donde era el techo de un TEXT de MySQL. Acá la
     * columna es un TEXT de PostgreSQL, que no tiene ese límite, así que deja de ser una
     * restricción del motor y pasa a ser una decisión: 64 KB de contexto alcanzan de sobra
     * para una traza, y lo que pase de ahí es un teléfono mandando algo que no queremos en
     * la tabla. Ver `ErrorLogController`.
     */
    public const LARGO_MAXIMO_DE_EXTRA = 65_535;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'source' => ['nullable', 'string', 'max:30'],
            'context' => ['required', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:2000'],
            'platform' => ['required', 'string', 'max:20'],
            'app_version' => ['required', 'string', 'max:20'],
            // Sin tipo: las apps mandan un objeto, pero también mandan `{tipo:
            // 'desconocido', ...}` con lo que sea que hayan atrapado. Qué se guarda y qué
            // se descarta lo decide el controlador.
            'extra' => ['nullable'],
        ];
    }
}
