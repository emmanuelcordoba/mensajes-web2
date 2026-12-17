<?php

namespace App\Console\Commands;

use App\Models\ActividadCadete;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Cierra los tramos de actividad que quedaron abiertos y hace días que no se mueven.
 *
 * Es el equivalente de `pedidos:limpiar-sin-terminar` para `actividades_cadetes`. Un tramo
 * con `fin` en NULL significa «el cadete está en la app»; si nunca se cerró, queda diciendo
 * eso para siempre. Son **99.093** en producción, el más viejo de **mayo de 2020**, y
 * **94.031** pertenecen a cadetes que hoy ni siquiera están en la app.
 *
 * ⚠️ **La causa ya está arreglada, esto limpia lo que quedó.** El fin se escribía sólo en
 * `cambiarEstado()` y sólo desde `activo-app`, así que al cerrar sesión, con un pedido en
 * curso, o cuando la central lo sacaba de la cola, el tramo no se cerraba nunca: es
 * PANEL-17. Hoy lo cierra `Cadete` al guardar, en cualquier camino que lo saque de la app.
 * Lo de antes sigue abierto y nadie lo va a cerrar solo.
 *
 * ⚠️ **Se cierra con `fin = inicio` y duración CERO, nunca con la hora de hoy.** No sabemos
 * cuándo terminó ese tramo, y cerrarlo con `now()` le inventaría años de trabajo a un cadete
 * —la duración se calcula por diferencia—. Cero no inventa nada y además **no mueve ningún
 * número de los que ya se ven**: `HistorialDelCadete` ya cuenta un tramo abierto como cero,
 * a propósito y por este mismo motivo. O sea que esta limpieza no le cambia a nadie las
 * horas que la pantalla le viene mostrando.
 *
 * ⚠️ **No toca al que está trabajando ahora.** El corte es por `inicio`, y dos días es de
 * sobra: una jornada no dura dos días. El tramo del cadete que está en la calle empezó hoy.
 *
 * ⚠️ **La primera corrida es el atraso de seis años y no pasa el tope.** Eso es lo que se
 * busca: el tope existe para que un día en que algo deje de cerrar tramos no se lleve medio
 * sistema por delante en silencio. Para la primera hay que pasarle un `--tope` grande a
 * mano, una vez, mirando el número que informa.
 */
class CerrarActividadesAbandonadas extends Command
{
    protected $signature = 'actividades:cerrar-abandonadas
                            {--dias=2 : Cuántos días lleva abierto para darlo por abandonado}
                            {--tope=2000 : Si hay más que esto, no toca nada y avisa}
                            {--aplicar : Cierra de verdad. Sin esta opción sólo informa}';

    protected $description = 'Cierra los tramos de actividad de cadetes que quedaron abiertos hace días.';

    public function handle(): int
    {
        $dias = max(1, (int) $this->option('dias'));
        $tope = max(1, (int) $this->option('tope'));
        $desde = now()->subDays($dias);

        $cuantos = $this->lasAbandonadas($dias)->count();

        if ($cuantos === 0) {
            $this->info("Ningún tramo de actividad abierto de más de {$dias} días.");

            return self::SUCCESS;
        }

        if ($cuantos > $tope) {
            $aviso = "Hay {$cuantos} tramos abiertos de más de {$dias} días, y el tope es {$tope}."
                .' No se tocó ninguno.';

            // ⚠️ `warning` y no `info`: así queda en Telescope, que es donde se mira lo que
            // no anduvo. Ver `TelescopeServiceProvider::esUnLogQueImporta()`.
            Log::warning('Cierre de actividades abandonadas frenado por el tope', [
                'cuantos' => $cuantos,
                'tope' => $tope,
                'dias' => $dias,
            ]);

            $this->error($aviso);

            return self::FAILURE;
        }

        if (! $this->option('aplicar')) {
            $this->info("Se cerrarían {$cuantos} tramos abiertos desde antes de {$desde->toDateString()}.");
            $this->line('  Con <fg=cyan>--aplicar</> se hace de verdad.');

            return self::SUCCESS;
        }

        // ⚠️ `toBase()` y un `fin` que sale de la propia columna: son decenas de miles de
        // filas y traerlas al modelo para cerrarlas de a una son decenas de miles de
        // consultas. Bajando al constructor de consultas es un UPDATE, y `inicio` —que es
        // la antigüedad de cada tramo y lo que explica el corte— no se toca.
        $cerrados = $this->lasAbandonadas($dias)->toBase()->update([
            'fin' => DB::raw('inicio'),
            'duracion' => 0,
            'updated_at' => now(),
        ]);

        Log::info('Tramos de actividad abandonados cerrados', [
            'cuantos' => $cerrados,
            'dias' => $dias,
            'desde' => $desde->toDateTimeString(),
        ]);

        $this->info("Cerrados {$cerrados} tramos de actividad abiertos de más de {$dias} días.");

        return self::SUCCESS;
    }

    /**
     * Los tramos abandonados: abiertos y empezados hace más de `$dias`.
     *
     * @return Builder<ActividadCadete>
     */
    private function lasAbandonadas(int $dias): Builder
    {
        return ActividadCadete::query()
            ->whereNull('fin')
            ->where('inicio', '<', now()->subDays($dias));
    }
}
