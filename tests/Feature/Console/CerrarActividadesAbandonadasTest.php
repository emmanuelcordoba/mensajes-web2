<?php

use App\Models\ActividadCadete;
use App\Models\Cadete;
use App\Services\HistorialDelCadete;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/*
| El cierre de los tramos de actividad que quedaron abiertos.
|
| Un tramo con `fin` en NULL significa «el cadete está en la app». El fin se escribía sólo
| en un camino —PANEL-17—, así que al cerrar sesión, con un pedido en curso, o cuando la
| central lo sacaba de la cola, el tramo no se cerraba nunca. La causa ya está arreglada;
| esto limpia los 99.093 que quedaron, el más viejo de mayo de 2020.
|
| ⚠️ Lo que estos tests sujetan, además de a quién cierra, es **con qué lo cierra**: duración
| cero y no la hora de hoy, que le inventaría años de trabajo al cadete.
*/

/** Un tramo abierto que empezó entonces. */
function unTramoAbiertoDesde(CarbonInterface $cuando, ?Cadete $cadete = null): ActividadCadete
{
    return ActividadCadete::factory()->abierta()->create([
        'cadete_id' => ($cadete ?? Cadete::factory()->create())->id,
        'inicio' => $cuando,
    ]);
}

test('it closes the stretches nobody ever closed', function () {
    $viejo = unTramoAbiertoDesde(now()->subDays(3));
    $masViejo = unTramoAbiertoDesde(now()->subYears(5));

    $this->artisan('actividades:cerrar-abandonadas --aplicar')
        ->expectsOutputToContain('Cerrados 2')
        ->assertSuccessful();

    expect($viejo->fresh()->fin)->not->toBeNull()
        ->and($masViejo->fresh()->fin)->not->toBeNull();
});

test('it closes them with zero and never with today', function () {
    // ⚠️ Cerrar con `now()` un tramo de 2020 le inventaría cinco años de trabajo: la
    // duración se calcula por diferencia contra el inicio.
    $inicio = now()->subYears(5)->startOfDay();
    $tramo = unTramoAbiertoDesde($inicio);

    $this->artisan('actividades:cerrar-abandonadas --aplicar')->assertSuccessful();

    $cerrado = $tramo->fresh();

    expect($cerrado->duracion)->toBe(0)
        ->and($cerrado->fin->toDateTimeString())->toBe($inicio->toDateTimeString())
        // Y el inicio es la antigüedad del tramo: es lo que explica por qué se cerró.
        ->and($cerrado->inicio->toDateTimeString())->toBe($inicio->toDateTimeString());
});

test('the hours the screen shows do not move', function () {
    // El motivo de cerrar con cero: `HistorialDelCadete` ya cuenta un tramo abierto como
    // cero, a propósito. Si esta limpieza cambiara un total, le estaría cambiando al cadete
    // lo que la pantalla le viene mostrando.
    $cadete = Cadete::factory()->create();
    unTramoAbiertoDesde(now()->subDays(3), $cadete);

    $antes = (new HistorialDelCadete)->para($cadete);

    $this->artisan('actividades:cerrar-abandonadas --aplicar')->assertSuccessful();

    expect((new HistorialDelCadete)->para($cadete))->toEqual($antes);
});

test('the cadete who is working right now is not touched', function () {
    // Una jornada no dura dos días: el tramo del que está en la calle empezó hoy.
    $deHoy = unTramoAbiertoDesde(now()->subHours(6));
    $deAyer = unTramoAbiertoDesde(now()->subHours(30));

    $this->artisan('actividades:cerrar-abandonadas --aplicar')->assertSuccessful();

    expect($deHoy->fresh()->fin)->toBeNull()
        ->and($deAyer->fresh()->fin)->toBeNull();
});

test('a stretch that was already closed is none of its business', function () {
    $cerrado = ActividadCadete::factory()->create([
        'inicio' => now()->subYears(3),
        'fin' => now()->subYears(3)->addHours(4),
        'duracion' => 14_400,
    ]);

    $this->artisan('actividades:cerrar-abandonadas --aplicar')->assertSuccessful();

    expect($cerrado->fresh()->duracion)->toBe(14_400);
});

test('without --aplicar it only says what it would do', function () {
    $tramo = unTramoAbiertoDesde(now()->subDays(60));

    $this->artisan('actividades:cerrar-abandonadas')
        ->expectsOutputToContain('Se cerrarían 1')
        ->assertSuccessful();

    expect($tramo->fresh()->fin)->toBeNull();
});

test('with too many it does not touch anything and leaves it written', function () {
    // ⚠️ El tope no ahorra trabajo: está para que un día en que algo deje de cerrar tramos
    // no se lleve medio sistema por delante en silencio. La primera corrida —el atraso de
    // seis años— lo pasa a propósito, y se destraba a mano mirando el número.
    Log::spy();

    $uno = unTramoAbiertoDesde(now()->subDays(40));
    unTramoAbiertoDesde(now()->subDays(40));

    $this->artisan('actividades:cerrar-abandonadas --aplicar --tope=1')
        ->expectsOutputToContain('No se tocó ninguno')
        ->assertFailed();

    expect($uno->fresh()->fin)->toBeNull();

    // `warning`, que es el nivel que Telescope guarda.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje, array $datos): bool => str_contains($mensaje, 'tope')
            && $datos['cuantos'] === 2);
});

test('the days can be changed', function () {
    $tramo = unTramoAbiertoDesde(now()->subHours(10));

    $this->artisan('actividades:cerrar-abandonadas --aplicar --dias=1')->assertSuccessful();

    expect($tramo->fresh()->fin)->toBeNull();

    $deAyer = unTramoAbiertoDesde(now()->subHours(30));

    $this->artisan('actividades:cerrar-abandonadas --aplicar --dias=1')->assertSuccessful();

    expect($deAyer->fresh()->fin)->not->toBeNull();
});
