<?php

use App\Http\Middleware\VerificarVersionDeLaApp;
use App\Models\Cadete;
use App\Models\Rol;
use App\Models\User;
use App\Services\DispositivoDelCadete;
use App\Support\VersionDeLaApp;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/*
| El piso de versión de la app del cadete: la palanca para sacarla de la calle.
|
| ⚠️ **Viene apagada**, así que el primer test es el que más importa: con el piso sin
| configurar, una versión vieja —o ninguna versión— pasa exactamente como antes. Cualquier
| cosa que haga que esto empiece a rechazar sin que nadie suba el piso deja a 300 cadetes sin
| poder trabajar.
|
| ⚠️ **Y lo que se rechaza se rechaza en un formato que la app publicada sabe leer.** Leído
| `auth.interceptor.ts`: no reintenta ningún 4xx y sólo desloguea en 401, así que el 426 llega
| entero a la pantalla. `estado.page.ts:181` —ponerse activo— y `pedidos.page.ts:75,91`
| —aceptar y rechazar— ponen `err.error.error` directo en un alerta, que son justo las
| acciones con las que un cadete empieza a trabajar. Por eso el cuerpo lleva `error` y por eso
| el mensaje está escrito para que lo lea él.
*/

const PISO_DE_VERSION = '2.3.19';

/** La clave de configuración donde vive el piso del cadete. */
const CLAVE_DEL_PISO = 'api.version_minima.cadete';

/**
 * Un cadete con su cuenta y un token, para pegarle a la API.
 *
 * ⚠️ Con nombre propio porque una función declarada en un archivo de tests es GLOBAL:
 * `unCadeteConToken` ya está tomada por `TopeDePedidosTest` y `unCadeteDelDispositivo` por
 * `DispositivoTest`. El choque no aparece corriendo este archivo solo, sólo con la suite
 * entera.
 */
function elTokenDeUnCadeteDelPiso(int $movil = 77): string
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);

    $usuario = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'piso'.$movil.'@example.test',
        'password' => 'LaClaveDelCadete.1',
    ]);

    Cadete::factory()->create([
        'user_id' => $usuario->id,
        'numero_movil' => $movil,
        'estado' => Cadete::ESTADO_INACTIVO,
        'modalidad_cobranza' => Cadete::COBRANZA_SEMANAL,
    ]);

    return $usuario->createToken(DispositivoDelCadete::NOMBRE_DEL_TOKEN)->plainTextToken;
}

/** Un pedido cualquiera de los que necesitan token, con la versión que diga. */
function pegarleALaApi(string $token, ?string $version): TestResponse
{
    $peticion = test()->withToken($token);

    if ($version !== null) {
        $peticion = $peticion->withHeader(VersionDeLaApp::CABECERA, $version);
    }

    return $peticion->getJson('/api/getcadete');
}

// ------------------------------------------------------------------- la palanca, baja

test('⚠️ sin piso configurado no se mira nada, que es como está hoy', function () {
    // Es el estado normal del sistema. Si esto falla, el piso se prendió solo.
    //
    // ⚠️ `toBeEmpty()` y no `toBeNull()`: «apagado» tiene DOS representaciones según de
    // dónde venga el entorno. Sin la clave en el `.env`, `env()` devuelve null; con la clave
    // declarada y sin valor —que es como la trae `.env.example`, y por lo tanto como queda
    // en CI— devuelve string vacío. El middleware acepta las dos (`! is_string($piso) ||
    // $piso === ''`), así que lo que se afirma acá es que está apagado, no de qué forma.
    expect(config(CLAVE_DEL_PISO))->toBeEmpty();

    $token = elTokenDeUnCadeteDelPiso();

    // Ni una versión vieja ni la falta de la cabecera cambian nada.
    pegarleALaApi($token, '1.0.0')->assertOk();
    pegarleALaApi($token, null)->assertOk();
});

test('un piso vacío también es apagado', function () {
    // Que es lo que deja una variable de entorno declarada y sin valor.
    config([CLAVE_DEL_PISO => '']);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(), '1.0.0')->assertOk();
});

// ------------------------------------------------------------------- la palanca, arriba

test('por debajo del piso la API contesta 426', function () {
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(), '2.3.14')
        ->assertStatus(VerificarVersionDeLaApp::CODIGO);
});

test('⚠️ y lo contesta en el formato que la app publicada sabe leer', function () {
    // `estado.page.ts` y `pedidos.page.ts` ponen `err.error.error` en el alerta. Sin la clave
    // `error` la app muestra «Hubo un error.» y el cadete no se entera de qué tiene que hacer.
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(), '2.3.14')
        ->assertStatus(426)
        ->assertJson([
            'error' => VerificarVersionDeLaApp::MENSAJE,
            'code' => 426,
        ]);
});

test('desde el piso para arriba pasa', function () {
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    $token = elTokenDeUnCadeteDelPiso();

    pegarleALaApi($token, PISO_DE_VERSION)->assertOk();
    pegarleALaApi($token, '2.4.0')->assertOk();
    pegarleALaApi($token, '3.0.0')->assertOk();
});

test('⚠️ la 2.3.9 queda por debajo de la 2.3.14, que como texto sería al revés', function () {
    // El caso que hace que esto no se pueda comparar con `>=` a secas.
    config([CLAVE_DEL_PISO => '2.3.14']);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(), '2.3.9')->assertStatus(426);
});

test('sin la cabecera queda afuera, porque eso es una versión anterior a la 2.3.14', function () {
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(), null)->assertStatus(426);
});

test('lo que no se entiende como versión también queda afuera', function () {
    // Falla cerrado: si la cabecera no empieza con un número, no hay con qué comparar.
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    $token = elTokenDeUnCadeteDelPiso();

    pegarleALaApi($token, 'ultima')->assertStatus(426);
    pegarleALaApi($token, '@@@')->assertStatus(426);
});

// ------------------------------------------------------------------- lo que queda afuera

test('⚠️ el login NO se bloquea, o no habría dónde mostrarle el mensaje', function () {
    // Y además es donde `DispositivoDelCadete` anota la versión, así que dejándolo abierto se
    // puede seguir viendo desde el panel qué corre el teléfono que quedó afuera.
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);
    $usuario = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'pisologin@example.test',
        'password' => 'LaClaveDelCadete.1',
    ]);
    Cadete::factory()->create([
        'user_id' => $usuario->id,
        'numero_movil' => 78,
        'estado' => Cadete::ESTADO_INACTIVO,
        'modalidad_cobranza' => Cadete::COBRANZA_SEMANAL,
    ]);

    test()
        ->withHeader(VersionDeLaApp::CABECERA, '2.3.14')
        ->postJson('/api/cadetes/login', [
            'email' => 'pisologin@example.test',
            'password' => 'LaClaveDelCadete.1',
        ])
        ->assertOk();

    expect($usuario->cadete->refresh()->version_app)->toBe('2.3.14');
});

test('⚠️ el reporte de errores tampoco, que es por donde uno se entera de lo que pasó', function () {
    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    // Lo que importa es que el piso no lo toque: el 426 sería la falla.
    $respuesta = test()
        ->withHeader(VersionDeLaApp::CABECERA, '2.3.14')
        ->postJson('/api/errors', []);

    expect($respuesta->status())->not->toBe(426);
});

// ------------------------------------------------------------------- el rastro

test('cada rechazo deja escrito de quién fue y con qué versión', function () {
    // Es lo único que dice a cuántos cadetes dejó afuera el piso. Sin eso, subirlo es a
    // ciegas y bajarlo también.
    Log::spy();

    config([CLAVE_DEL_PISO => PISO_DE_VERSION]);

    pegarleALaApi(elTokenDeUnCadeteDelPiso(905), '2.3.14')->assertStatus(426);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje, array $contexto): bool => $mensaje === 'Pedido rechazado por el piso de versión de la app'
            && $contexto['app'] === 'cadete'
            && $contexto['ruta'] === 'api/getcadete'
            && $contexto['movil'] === 905
            && $contexto['version_app'] === '2.3.14'
            && $contexto['piso'] === PISO_DE_VERSION)
        ->once();
});
