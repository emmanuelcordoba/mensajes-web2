<?php

use App\Http\Requests\Api\CadeteApp\V1\ReportarErrorRequest;
use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\ErrorLog;
use App\Models\Rol;
use App\Models\User;
use App\Providers\AppServiceProvider;

/*
| `/api/errors`: lo que las apps reportan cuando algo se les rompió en el teléfono.
|
| ⚠️ **No está bajo `CadeteApp` ni bajo `ClienteApp` porque no es de ninguna de las dos.**
| Las dos apps mandan el mismo cuerpo desde su `error-report.service.ts`, y en el sistema
| viejo la ruta vive en `Api\ErrorLogController`, afuera de los cuatro consumidores.
|
| ⚠️ Lo que estos tests fijan es que un reporte NO se pierda: es una tabla que existe para
| no perder errores, así que cada caso raro —sin token, con el token vencido, con un `extra`
| gigante, sin `message`— tiene que terminar en una fila igual.
*/

/** El cuerpo que arman las dos apps, con los seis campos que mandan. */
function unReporteDeError(array $cambios = []): array
{
    return array_merge([
        'source' => ErrorLog::CLIENTE_APP,
        'context' => 'login.sinUsuarioEnEl424',
        'message' => 'Http failure response for /api/clientesapp/login: 424',
        'timestamp' => '2026-11-24T10:00:00.000Z',
        'platform' => 'android',
        'app_version' => '2.3.8',
        'extra' => ['tipo' => 'http', 'status' => 424],
    ], $cambios);
}

/**
 * Deja el proceso como si fuera el primer pedido del día.
 *
 * ⚠️ Hace falta en el test del tope: uno de los tests de más arriba autentica con sanctum,
 * y el guard se queda con esa cuenta para todo lo que venga después en el mismo proceso.
 * Sin esto, el tope contaría por cuenta y no por IP, que es lo contrario de lo que pasa en
 * producción con una ruta pública. Es el `comoUnPedidoNuevo()` de `TopeDePedidosTest`, acá
 * con otro nombre porque las funciones de Pest son globales.
 */
function comoUnReporteNuevo(): void
{
    app('auth')->forgetGuards();
    config(['auth.defaults.guard' => 'web']);
}

/** ⚠️ No se llama `unCadeteConToken`: ese nombre ya es de `TopeDePedidosTest`, y las
 * funciones de Pest son globales. */
function unCadeteQueReporta(): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);

    $usuario = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'cadete@example.test',
    ]);

    Cadete::factory()->create(['user_id' => $usuario->id, 'numero_movil' => 77]);

    return $usuario;
}

// --------------------------------------------------------------------- el camino normal

test('a report from an app with no session is stored anyway', function () {
    // ⚠️ Es la mitad de lo que interesa: el login que falla, el token vencido, el arranque
    // que no levanta. Si hiciera falta token, de esos no se sabría nunca.
    $this->postJson('/api/errors', unReporteDeError())
        ->assertStatus(201)
        ->assertExactJson(['ok' => true]);

    $log = ErrorLog::query()->sole();

    expect($log->source)->toBe(ErrorLog::CLIENTE_APP)
        ->and($log->context)->toBe('login.sinUsuarioEnEl424')
        ->and($log->platform)->toBe('android')
        ->and($log->app_version)->toBe('2.3.8')
        ->and($log->user_id)->toBeNull()
        ->and($log->user_email)->toBeNull();
});

test('with a good token the report says whose it was', function () {
    $usuario = unCadeteQueReporta();
    $token = $usuario->createToken('app-cadetes')->plainTextToken;

    $this->withToken($token)
        ->postJson('/api/errors', unReporteDeError(['source' => ErrorLog::CADETE_APP]))
        ->assertStatus(201);

    $log = ErrorLog::query()->sole();

    expect($log->user_id)->toBe($usuario->id)
        ->and($log->user_email)->toBe('cadete@example.test');
});

test('a dead token does not lose the report, which is the case that matters most', function () {
    // ⚠️ Justamente el error que la app está reportando puede SER que se quedó sin sesión.
    // Un 401 acá perdería el reporte que explica el 401.
    $this->withToken('1|esteTokenNoExisteYNuncaExistio')
        ->postJson('/api/errors', unReporteDeError())
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->user_id)->toBeNull();
});

test('a client of the app can report too, and it is the same door', function () {
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente App']);
    $usuario = User::factory()->create(['rol_id' => $rol->id, 'email' => 'cliente@example.test']);
    Cliente::factory()->deLaApp()->create(['user_id' => $usuario->id]);

    $this->withToken($usuario->createToken('app-clientes')->plainTextToken)
        ->postJson('/api/errors', unReporteDeError())
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->user_email)->toBe('cliente@example.test');
});

// ------------------------------------------------------------------------------- `extra`

test('extra travels as text, because the column is text and nobody casts it', function () {
    $this->postJson('/api/errors', unReporteDeError(['extra' => ['tipo' => 'js', 'name' => 'TypeError']]))
        ->assertStatus(201);

    $extra = ErrorLog::query()->sole()->extra;

    expect($extra)->toBeString()
        ->and(json_decode((string) $extra, true))->toBe(['tipo' => 'js', 'name' => 'TypeError']);
});

test('an extra that is already text is stored as it came, with no extra quotes', function () {
    $this->postJson('/api/errors', unReporteDeError(['extra' => 'se rompio y no se por que']))
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->extra)->toBe('se rompio y no se por que');
});

test('an extra too big is dropped, and the report is kept', function () {
    // ⚠️ Perder el contexto es molesto; perder el reporte es peor.
    $enorme = ['traza' => str_repeat('x', ReportarErrorRequest::LARGO_MAXIMO_DE_EXTRA + 100)];

    $this->postJson('/api/errors', unReporteDeError(['extra' => $enorme]))
        ->assertStatus(201);

    $log = ErrorLog::query()->sole();

    expect($log->extra)->toBeNull()
        ->and($log->context)->toBe('login.sinUsuarioEnEl424');
});

// ------------------------------------------------------------------------- lo que falta

test('a report with no message is accepted, because an HttpErrorResponse has none', function () {
    $this->postJson('/api/errors', unReporteDeError(['message' => null]))
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->message)->toBeNull();
});

test('a report with no source is filed as unknown, like the old system', function () {
    $this->postJson('/api/errors', unReporteDeError(['source' => null]))
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->source)->toBe(ErrorLog::DESCONOCIDA);
});

test('the timestamp the phone sends is ignored, and the server date is the one kept', function () {
    // ⚠️ La hora del teléfono puede estar corrida años si alguien tiene mal el reloj.
    $this->postJson('/api/errors', unReporteDeError(['timestamp' => '1999-01-01T00:00:00.000Z']))
        ->assertStatus(201);

    expect(ErrorLog::query()->sole()->created_at->year)->toBe(now()->year);
});

test('without context there is nothing to file, and the 422 goes in the shape the app reads', function () {
    $respuesta = $this->postJson('/api/errors', unReporteDeError(['context' => null]))
        ->assertStatus(422);

    expect($respuesta->json('code'))->toBe(422)
        ->and($respuesta->json('error'))->toHaveKey('context');

    expect(ErrorLog::query()->count())->toBe(0);
});

test('platform and app_version are required, because the app always sends them', function () {
    $this->postJson('/api/errors', unReporteDeError(['platform' => null]))->assertStatus(422);
    $this->postJson('/api/errors', unReporteDeError(['app_version' => null]))->assertStatus(422);

    expect(ErrorLog::query()->count())->toBe(0);
});

// ------------------------------------------------------------------------------ el tope

test('an app in a loop runs out of its own bucket and keeps the one it works with', function () {
    // ⚠️ **Es el mismo caso que el del móvil 1716 con las ubicaciones**: el teléfono roto
    // se comía sus propios 120 y después no podía ni ver un pedido. Depende de un detalle
    // de `ThrottleRequests::handleRequest()`: comprueba TODOS los límites primero y recién
    // después suma, así que el reporte que se pasa se cae sin tocar el balde general.
    $tope = AppServiceProvider::REPORTES_DE_ERROR_POR_MINUTO;

    foreach (range(1, $tope) as $ignorado) {
        comoUnReporteNuevo();
        $this->postJson('/api/errors', unReporteDeError())->assertStatus(201);
    }

    // Y cincuenta más rebotando, que es como se ve un bucle de verdad.
    foreach (range(1, 50) as $ignorado) {
        comoUnReporteNuevo();
        $this->postJson('/api/errors', unReporteDeError())->assertStatus(429);
    }

    // Sólo se guardaron las que pasaron.
    expect(ErrorLog::query()->count())->toBe($tope);

    // Y lo demás sigue entrando: las rechazadas no gastaron del balde general.
    comoUnReporteNuevo();
    $login = $this->postJson('/api/cadetes/login', [
        'email' => 'nadie@example.test',
        'password' => 'x',
    ]);

    expect($login->getStatusCode())->not->toBe(429);
});
