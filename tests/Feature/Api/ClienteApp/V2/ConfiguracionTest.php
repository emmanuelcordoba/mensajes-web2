<?php

use App\Models\Cliente;
use App\Models\Rol;
use App\Models\User;
use App\Support\Cobertura;
use App\Support\Ubicacion;

/*
| La configuración que la app pide en vez de tenerla escrita adentro.
|
| ⚠️ El problema que resuelve: la app publicada tiene el área de cobertura duplicada a mano
| —`LOCALIDADES_CUBIERTAS` en `alta.page.ts:39`, la provincia contra el literal `'Tucumán'` en
| la 324, el rectángulo del buscador en `modal-direccion.page.ts:22-23`—, así que agregar una
| localidad obliga a publicar en Play y esperar que todos actualicen. Mientras tanto el
| servidor acepta una dirección que la app rechaza, o al revés.
|
| Lo que estos tests fijan es que lo que viaja sea exactamente lo mismo que decide el
| servidor. Un endpoint que devuelva «su propia idea» de la cobertura sería peor que el
| duplicado: al menos hoy las dos copias son visibles.
*/

function unClienteQuePideLaConfiguracion(): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'configuracion-'.fake()->unique()->numerify('####').'@example.test',
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create([
        'user_id' => $cuenta->id,
        'plataforma' => Cliente::PLATAFORMA_APP,
    ]);
}

test('the coverage area travels, so the app stops having it written inside', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->json('cobertura');

    expect($cobertura)->toHaveKeys(['provincia', 'localidades', 'centro', 'rectangulo'])
        // ⚠️ La provincia viaja, no sólo las localidades: la app hoy la compara contra el
        // literal `'Tucumán'`, que es la mitad del criterio y la que nadie se acuerda de que
        // está escrita.
        ->and($cobertura['provincia'])->toBe('Tucumán')
        ->and($cobertura['localidades'])->toContain('San Miguel de Tucumán')
        ->and($cobertura['localidades'])->toContain('Alderetes');
});

test('what travels is exactly what the server uses to decide', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    // Es la prueba que importa: si el endpoint devolviera una lista distinta de la que aplica
    // `Ubicacion::estaEnCobertura()`, el duplicado seguiría existiendo pero invisible.
    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->json('cobertura');

    expect($cobertura['localidades'])->toBe(Ubicacion::localidades())
        ->and($cobertura['provincia'])->toBe(Cobertura::provincia());

    // Y lo mismo al revés: una localidad que viaja tiene que ser aceptada de verdad.
    foreach ($cobertura['localidades'] as $localidad) {
        $punto = new Ubicacion;
        $punto->provincia = $cobertura['provincia'];
        $punto->localidad = $localidad;

        expect($punto->estaEnCobertura())->toBeTrue($localidad);
    }
});

test('a locality added to the config shows up without touching the app', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    // Es el punto de toda la tarjeta: esto antes era publicar una versión en Play.
    config(['cobertura.localidades' => ['San Miguel de Tucumán', 'Lules']]);

    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->json('cobertura');

    expect($cobertura['localidades'])->toBe(['San Miguel de Tucumán', 'Lules']);
});

test('the map centre and the search rectangle travel too', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->json('cobertura');

    // Los valores son los que la app tiene escritos hoy: `CENTRO_DEL_MAPA` en `alta.page.ts:37`
    // y `SUROESTE` / `NORESTE` en `modal-direccion.page.ts:22-23`. Que coincidan es lo que hace
    // que la app pueda empezar a leerlos sin que nada se mueva.
    expect($cobertura['centro'])->toBe(['lat' => -26.82553418684252, 'lon' => -65.22374057177582])
        ->and($cobertura['rectangulo']['suroeste'])->toBe(['lat' => -26.93, 'lon' => -65.37])
        ->and($cobertura['rectangulo']['noreste'])->toBe(['lat' => -26.71, 'lon' => -64.98]);
});

test('the coordinates are called lat and lon, like everywhere else in this API', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->json('cobertura');

    // ⚠️ `lon` y no `lng`. En el SDK de Google son `lat`/`lng`, así que la app tiene que
    // renombrar al armar el `LatLngBounds` — ya lo hace para las direcciones guardadas, y tener
    // `lon` en un endpoint y `lng` en otro sería peor que renombrar.
    expect($cobertura['centro'])->toHaveKey('lon')
        ->and($cobertura['centro'])->not->toHaveKey('lng')
        ->and($cobertura['rectangulo']['noreste'])->not->toHaveKey('lng');
});

test('an incomplete config does not break the app on startup', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    // Un `config/cobertura.php` sin el rectángulo tiene que dar un mapa centrado en el cero y
    // no un 500 en el arranque de la app: el error se ve en la pantalla y se arregla, mientras
    // que una app que no arranca no dice qué le falta.
    config(['cobertura.rectangulo' => null, 'cobertura.centro' => null]);

    $cobertura = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk()
        ->json('cobertura');

    // Los ceros llegan como `0` y no como `0.0`: JSON no distingue, y el `0.0` del servidor se
    // serializa sin la parte decimal. Las coordenadas de verdad sí llegan con decimales, que es
    // lo que fija la prueba de más arriba.
    expect($cobertura['centro'])->toBe(['lat' => 0, 'lon' => 0])
        ->and($cobertura['rectangulo']['suroeste'])->toBe(['lat' => 0, 'lon' => 0]);
});

test('the response carries an ETag and answers 304 when nothing changed', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    $primera = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertOk();

    $etag = $primera->headers->get('ETag');

    expect($etag)->not->toBeNull();

    // Así la app puede preguntar en cada arranque si cambió algo y pagar sólo los encabezados
    // cuando no.
    $this->actingAs($cliente->user, 'sanctum')
        ->withHeaders(['If-None-Match' => $etag])
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertStatus(304);
});

test('the ETag changes when the coverage changes', function () {
    $cliente = unClienteQuePideLaConfiguracion();

    $antes = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->headers->get('ETag');

    config(['cobertura.localidades' => ['San Miguel de Tucumán', 'Lules']]);

    $despues = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->headers->get('ETag');

    // Si no cambiara, la app se quedaría con la cobertura vieja para siempre: el 304 pasaría a
    // ser una mentira en vez de un ahorro.
    expect($despues)->not->toBe($antes);
});

test('the configuration needs a token and the client app role', function () {
    $this->getJson('/api/v2/clientesapp/configuracion')->assertUnauthorized();

    $cadete = User::factory()->create([
        'rol_id' => Rol::query()->firstOrCreate(
            ['rol' => Rol::CADETE],
            ['display_rol' => 'Cadete']
        )->id,
        'email_verified_at' => now(),
    ]);

    // No es secreto, pero tampoco hay motivo para abrirlo: la pantalla que lo necesita es el
    // alta, y para eso ya hace falta estar logueado.
    $this->actingAs($cadete, 'sanctum')
        ->getJson('/api/v2/clientesapp/configuracion')
        ->assertForbidden();
});
