<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('sanctum:prune-expired --hours=24')->daily();

/*
| La poda de Telescope.
|
| ⚠️ Sin esto la tabla crece para siempre. Treinta días es a propósito más que el día que
| deja ver el plan de Laravel Cloud: la idea de haber instalado esto es justamente poder
| mirar lo de la semana pasada.
*/
Schedule::command('telescope:prune --hours=720')->daily();

/*
| Los pedidos que nadie cerró nunca.
|
| ⚠️ Un pedido Asignado o En curso se queda así para siempre si el cadete no lo finaliza, y
| mientras tanto **traba a su cadete**: `Cadete::tienePedidoSinTerminar()` es lo que decide
| si al entregar vuelve solo a la fila. Del sistema viejo vinieron 382, el más viejo de 2020,
| y se limpiaron a mano el 16/11/2026; esto es para que no se vuelva a juntar.
|
| De madrugada porque es una escritura sobre muchas filas y a esa hora no hay nadie
| trabajando. Treinta días es holgado: el pedido más viejo que estaba de verdad en la calle
| el día de la limpieza tenía seis.
*/
Schedule::command('pedidos:limpiar-sin-terminar --aplicar')->dailyAt('04:30');

/*
| Los tramos de actividad que nadie cerró.
|
| ⚠️ Un tramo abierto dice «el cadete está en la app», y hay 99.093 diciéndolo desde hace
| años: el fin se escribía en un solo camino —PANEL-17—, ya arreglado, pero lo viejo sigue
| ahí. Se cierran con duración cero, que es lo que `HistorialDelCadete` ya les asigna, así
| que la limpieza no le cambia a nadie las horas que viene viendo.
|
| ⚠️ **La primera corrida no va a hacer nada**: son decenas de miles y el tope la frena, que
| es justo para lo que está. Ese atraso se destraba a mano, una vez, con un `--tope` grande.
| De ahí en más esto junta lo del día.
|
| Después del de pedidos y por lo mismo: es una escritura sobre muchas filas y a esa hora no
| hay nadie trabajando.
*/
Schedule::command('actividades:cerrar-abandonadas --aplicar')->dailyAt('04:45');
