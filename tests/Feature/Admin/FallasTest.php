<?php

use App\Filament\Pages\Fallas;
use App\Models\Rol;
use App\Services\FallasDeLaApi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| La pantalla de fallas de /admin.
|
| Lee lo que guardó Telescope y lo cuenta. Telescope está apagado en los tests
| —`TELESCOPE_ENABLED` en phpunit.xml—, y está bien que así sea: lo que hay que probar es
| la lectura, y que las filas las escriba Telescope o este archivo da lo mismo. Lo que
| Telescope guarda y lo que etiqueta se prueba en producción el día que falle algo, que
| es para lo que está.
|
| ⚠️ Las consultas son de PostgreSQL y leen una columna de TEXTO, que es como Telescope la
| crea. **Y ya no entran al JSON**: el 2026-12-17 la pantalla daba 500 en producción porque
| una fila tenía un byte nulo adentro de `content`, y `\u0000` no se puede convertir a
| texto. Eso es lo que estos tests sujetan de verdad, y por eso hay uno que guarda una fila
| envenenada a propósito.
*/

beforeEach(function () {
    $this->actingAs(usuarioCon(Rol::ADMIN));
});

/** Una petición como la guarda Telescope. */
function unaPeticionGuardada(string $uri, int $codigo, ?int $movil = null, ?Carbon $cuando = null): string
{
    $uuid = (string) Str::uuid();

    DB::table('telescope_entries')->insert([
        'uuid' => $uuid,
        'batch_id' => (string) Str::uuid(),
        'type' => 'request',
        'should_display_on_index' => true,
        'content' => json_encode([
            'uri' => $uri,
            'method' => 'POST',
            'response_status' => $codigo,
        ]),
        'created_at' => $cuando ?? Carbon::now(),
    ]);

    DB::table('telescope_entries_tags')->insert([
        'entry_uuid' => $uuid,
        'tag' => 'codigo:'.$codigo,
    ]);

    if ($movil !== null) {
        DB::table('telescope_entries_tags')->insert([
            'entry_uuid' => $uuid,
            'tag' => 'movil:'.$movil,
        ]);
    }

    return $uuid;
}

/** Una excepción como la guarda Telescope. */
function unaExcepcionGuardada(string $clase, string $mensaje): string
{
    $uuid = (string) Str::uuid();

    DB::table('telescope_entries')->insert([
        'uuid' => $uuid,
        'batch_id' => (string) Str::uuid(),
        'type' => 'exception',
        'should_display_on_index' => true,
        'content' => json_encode(['class' => $clase, 'message' => $mensaje]),
        'created_at' => Carbon::now(),
    ]);

    return $uuid;
}

/**
 * Una petición cuyo `content` se escribe tal cual, sin pasar por `json_encode`.
 *
 * Hace falta porque lo que hay que guardar no es un JSON que PHP sepa producir: un
 * `\u0000` adentro del texto. Lo que lo guardó en producción fue Telescope, que escribe
 * ese escape cuando le entra un byte nulo en el cuerpo.
 */
function unaPeticionCruda(string $content, ?Carbon $cuando = null): string
{
    $uuid = (string) Str::uuid();

    DB::table('telescope_entries')->insert([
        'uuid' => $uuid,
        'batch_id' => (string) Str::uuid(),
        'type' => 'request',
        'should_display_on_index' => true,
        'content' => $content,
        'created_at' => $cuando ?? Carbon::now(),
    ]);

    return $uuid;
}

test('it counts what failed by code, route and movil', function () {
    unaPeticionGuardada('api/actualizarubicacion', 429, 142);
    unaPeticionGuardada('api/actualizarubicacion', 429, 142);
    unaPeticionGuardada('api/actualizarubicacion', 401);
    unaPeticionGuardada('api/getcadete', 500, 77);

    $fallas = app(FallasDeLaApi::class);

    expect($fallas->total(7))->toBe(4);

    // Como mapa y con `toEqual`: entre dos códigos que empataron en uno, cuál sale
    // primero lo decide PostgreSQL, y no es algo que este archivo tenga que fijar.
    expect($fallas->porCodigo(7)->pluck('cuantas', 'codigo')->all())
        ->toEqual([429 => 2, 500 => 1, 401 => 1]);

    expect($fallas->porRuta(7)->first())
        ->toBe(['ruta' => 'api/actualizarubicacion', 'codigo' => 429, 'cuantas' => 2]);

    // ⚠️ La pregunta que motivó todo esto: si son muchos cadetes con un problema cada uno
    // o siempre el mismo teléfono. El 401 no tiene móvil porque no se supo quién era.
    expect($fallas->porMovil(7)->all())->toBe([
        ['movil' => 142, 'cuantas' => 2],
        ['movil' => 77, 'cuantas' => 1],
    ]);
});

test('what came out fine is not a failure', function () {
    unaPeticionGuardada('api/actualizarubicacion', 200, 142);
    unaPeticionGuardada('api/actualizarubicacion', 302);

    expect(app(FallasDeLaApi::class)->total(7))->toBe(0);
});

test('what is older than the days being looked at does not count', function () {
    unaPeticionGuardada('api/getcadete', 500, null, Carbon::now()->subDays(3));

    $fallas = app(FallasDeLaApi::class);

    expect($fallas->total(1))->toBe(0)
        ->and($fallas->total(7))->toBe(1);
});

test('the screen shows the codes, the movil and a way into Telescope', function () {
    $uuid = unaPeticionGuardada('api/actualizarubicacion', 429, 142);

    Livewire::test(Fallas::class)
        ->assertOk()
        ->assertSee('429')
        ->assertSee('api/actualizarubicacion')
        ->assertSee('Móvil 142')
        // El enlace al pedido entero, que es la otra mitad de esto.
        ->assertSee('/telescope/requests/'.$uuid, escape: false);
});

test('the days being looked at can be changed, and one day is not seven', function () {
    unaPeticionGuardada('api/getcadete', 500, null, Carbon::now()->subDays(3));

    Livewire::test(Fallas::class)
        ->assertSee('api/getcadete')
        ->set('dias', 1)
        ->assertDontSee('api/getcadete')
        ->assertSee('Nada falló');
});

test('a null byte inside an entry does not bring the whole screen down', function () {
    // ⚠️ **Esto es la caída del 2026-12-17.** En producción, con la ventana de 7 días —la de
    // por defecto—, la pantalla entera daba 500: «unsupported Unicode escape sequence,
    // \u0000 cannot be converted to text». Una sola fila con un byte nulo adentro voltea la
    // consulta COMPLETA, aunque el campo que se pida sea otro y aunque esa fila ni siquiera
    // aparezca en el resultado. Por eso acá hay una falla sana al lado: lo que se comprueba
    // es que se siga viendo.
    unaPeticionGuardada('api/getcadete', 500, 77);
    unaPeticionCruda('{"uri":"api\\/postularse","method":"POST","payload":{"foto":"\\u0000\\u0012"},"response_status":422}');

    $fallas = app(FallasDeLaApi::class);

    expect($fallas->total(7))->toBe(2)
        ->and($fallas->porCodigo(7)->pluck('cuantas', 'codigo')->all())->toEqual([500 => 1, 422 => 1])
        ->and($fallas->porRuta(7)->pluck('ruta')->all())->toContain('api/postularse')
        ->and($fallas->porDia(7)->sum('cuantas'))->toBe(2);

    Livewire::test(Fallas::class)
        ->assertOk()
        ->assertSee('api/getcadete');
});

test('a body that carries a decoy does not get read as the real thing', function () {
    // El precio de leer del texto en vez del JSON: hay que acertarle a la aparición. Un
    // cuerpo puede traer adentro algo que se parezca a los campos de arriba, y `payload` se
    // guarda ANTES de `response_status` y DESPUÉS de `uri`. Si alguna vez alguien invierte
    // los patrones, este test se cae.
    unaPeticionCruda('{"uri":"api\\/pedidos","method":"POST","payload":{"nota":"uri\\":\\"api\\/otra\\", response_status\\":200"},"response_status":500}');

    $fallas = app(FallasDeLaApi::class);

    expect($fallas->porRuta(7)->first())
        ->toBe(['ruta' => 'api/pedidos', 'codigo' => 500, 'cuantas' => 1]);
});

test('the exceptions come grouped by class, with their message', function () {
    // El mensaje se lee en PHP y no con un patrón: una excepción puede traer comillas
    // adentro, y ahí un `[^"]*` cortaría en la primera.
    // Las dos con el MISMO mensaje a propósito: de cada clase se guarda el `uuid` más alto
    // como representante, y cuál de los dos es eso no lo decide este archivo.
    unaExcepcionGuardada('Illuminate\\Database\\QueryException', 'No existe la columna "nombre"');
    unaExcepcionGuardada('Illuminate\\Database\\QueryException', 'No existe la columna "nombre"');
    unaExcepcionGuardada('RuntimeException', 'Algo pasó');

    $excepciones = app(FallasDeLaApi::class)->excepciones(7);

    expect($excepciones->first()['clase'])->toBe('Illuminate\\Database\\QueryException')
        ->and($excepciones->first()['cuantas'])->toBe(2)
        ->and($excepciones->pluck('mensaje')->all())->toContain('No existe la columna "nombre"');
});

test('a null byte in an exception message does not reach the screen either', function () {
    unaExcepcionGuardada('RuntimeException', 'Algo pasó');
    DB::table('telescope_entries')->insert([
        'uuid' => (string) Str::uuid(),
        'batch_id' => (string) Str::uuid(),
        'type' => 'exception',
        'should_display_on_index' => true,
        'content' => '{"class":"ErrorException","message":"binario \\u0000 adentro"}',
        'created_at' => Carbon::now(),
    ]);

    $mensajes = app(FallasDeLaApi::class)->excepciones(7)->pluck('mensaje')->all();

    expect($mensajes)->toContain('binario   adentro')
        ->and(implode('', $mensajes))->not->toContain("\x00");
});

test('an employee does not get in', function () {
    // ⚠️ A /admin entra sólo `admin`, y acá se ven cuerpos de pedidos de todo el sistema.
    // El recorte lo hace `User::canAccessPanel()`, no esta pantalla.
    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/admin/fallas')
        ->assertForbidden();
});
