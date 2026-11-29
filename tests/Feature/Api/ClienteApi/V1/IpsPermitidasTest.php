<?php

use App\Models\Rol;
use App\Models\User;
use App\Services\CredencialDeIntegracion;
use App\Support\IpDeQuienLlama;
use App\Support\IpsPermitidas;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

/*
| La lista de IP desde las que se acepta la credencial de un tercero.
|
| ⚠️ **Lo que de verdad se fija acá es DE DÓNDE se lee la IP**, que es lo que la tarjeta pedía
| que no se pudiera desarmar en silencio. El control en sí es una comparación; lo que se
| equivoca es la entrada. Medido el 2026-11-29 con la configuración de producción —Cloudflare
| delante y `laravel_cloud()` verdadero, que hace que el framework confíe en `*`—,
| `$request->ip()` devuelve **la primera** entrada de `X-Forwarded-For`, que es la que pone
| quien llama. Una lista comparada contra eso se saltea con una cabecera.
|
| ⚠️ **Por eso casi todas estas pruebas mandan la cadena a mano.** No es artificio: es
| exactamente lo que llega a producción, y es el único lugar donde se puede ejercitar.
*/

/** Una cuenta de integración con cliente asignado, lista para emitirle credencial. */
function unaCuentaConIps(?array $ips = null): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);

    return User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'desde-donde@example.test',
        'ips_api_permitidas' => $ips,
    ]);
}

/** Una petición autenticada con una credencial de verdad, como en `PedidosPorApiTest`. */
function credencialDe(User $cuenta): TestCase
{
    $credencial = (new CredencialDeIntegracion)->emitir(
        $cuenta,
        'Pruebas',
        array_keys(CredencialDeIntegracion::PERMISOS),
    );

    // El guard se queda con el primer usuario que resolvió. Ver `PedidosPorApiTest`.
    app('auth')->forgetGuards();

    return test()->withToken($credencial->plainTextToken);
}

/**
 * La lectura de un pedido que no existe.
 *
 * ⚠️ **Se usa el 404 como «pasó»**, y es a propósito: es la ruta más barata de la API —no
 * cotiza, no llama a Google, no escribe— así que lo único que esta prueba ejercita es la
 * puerta. Un 404 significa que el middleware lo dejó entrar; un 403, que lo paró.
 */
function laLecturaMasBarata(TestCase $peticion, array $cabeceras = [])
{
    return $peticion->withHeaders($cabeceras)->getJson('/api/clientesapi/pedidos/999999');
}

/** La cadena tal como la arma Cloudflare: lo que mandó el cliente, y la IP real al final. */
function cadenaDeCloudflare(string $real, ?string $loQueMandoElCliente = null): array
{
    $cadena = $loQueMandoElCliente === null ? $real : $loQueMandoElCliente.', '.$real;

    return [
        'X-Forwarded-For' => $cadena,
        IpDeQuienLlama::CABECERA_DE_CLOUDFLARE => $real,
    ];
}

// ------------------------------------------------------------- la lista vacía no controla

test('sin lista cargada, la credencial entra desde cualquier lado', function () {
    /*
    | ⚠️ Es la prueba que dice que esto no rompió nada. Ninguna de las cuentas que existían el
    | día que se agregó la columna tenía lista —9.090 cuentas, ninguna—, así que éste es el
    | camino por el que pasa todo el tráfico de hoy.
    */
    $cuenta = unaCuentaConIps(null);

    laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('203.0.113.77'))
        ->assertNotFound();
});

test('sin lista cargada ni cabeceras de proxy tampoco se mira nada', function () {
    // Como en local, donde no hay ningún proxy delante.
    laLecturaMasBarata(credencialDe(unaCuentaConIps(null)))->assertNotFound();
});

// ----------------------------------------------------------------- la lista sí controla

test('con lista cargada, entra desde una IP de la lista', function () {
    $cuenta = unaCuentaConIps(['181.10.20.30']);

    laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('181.10.20.30'))
        ->assertNotFound();
});

test('y desde otra IP recibe 403 con el formato de error de la API', function () {
    /*
    | ⚠️ **403 y no 401**: un 401 diría «tu credencial no sirve» y mandaría al tercero a
    | regenerarla, que no arregla nada y encima revoca la que tenía. Y en el formato
    | `{error, code}` del resto de la API, que sale de `ErroresDeLaApiDeIntegracion` porque
    | el middleware usa `abort(403, ...)`.
    */
    $cuenta = unaCuentaConIps(['181.10.20.30']);

    $respuesta = laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('45.6.7.8'));

    $respuesta->assertForbidden()->assertJsonStructure(['error', 'code']);

    expect($respuesta->json('code'))->toBe(403)
        // Se le dice SU IP, que es lo único accionable para él...
        ->and($respuesta->json('error'))->toContain('45.6.7.8')
        // ...y no la lista, que es de la cadetería.
        ->and($respuesta->json('error'))->not->toContain('181.10.20.30');
});

test('un rango CIDR cubre a todas las de adentro y a ninguna de afuera', function (string $ip, bool $pasa) {
    // ⚠️ Hace falta porque un tercero detrás de un par de salidas NAT da un /29 y no cinco
    // líneas sueltas. La comparación la hace `IpUtils` de Symfony, no una cuenta propia.
    $cuenta = unaCuentaConIps(['181.10.20.0/29']);

    $respuesta = laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare($ip));

    $pasa ? $respuesta->assertNotFound() : $respuesta->assertForbidden();
})->with([
    'la primera del rango' => ['181.10.20.0', true],
    'una del medio' => ['181.10.20.5', true],
    'la última del rango' => ['181.10.20.7', true],
    'la primera de afuera' => ['181.10.20.8', false],
]);

test('y una IPv6 se compara como IPv6', function () {
    // ⚠️ Está porque una comparación escrita a mano con `ip2long` falla en v6 en silencio:
    // devuelve false y la cuenta queda afuera de su propia API sin que nada lo diga.
    $cuenta = unaCuentaConIps(['2800:a4:1234::/48']);

    laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('2800:a4:1234:5678::1'))
        ->assertNotFound();

    laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('2800:a4:9999::1'))
        ->assertForbidden();
});

// --------------------------------------------------------- de dónde se lee la IP: el nudo

test('la IP que el cliente se pone a sí mismo NO alcanza para pasar', function () {
    /*
    | ⚠️ **Es la prueba por la que existe `IpDeQuienLlama`.** Cloudflare AGREGA la IP real al
    | final de `X-Forwarded-For` y deja adelante lo que mandó el cliente, así que un atacante
    | con el token filtrado manda `X-Forwarded-For: <una autorizada>` y la cadena queda
    | «autorizada, suya». Leído con `$request->ip()` —que en producción devuelve la PRIMERA—
    | pasaría. Leído desde la derecha, no.
    */
    $cuenta = unaCuentaConIps(['181.10.20.30']);

    laLecturaMasBarata(credencialDe($cuenta), [
        'X-Forwarded-For' => '181.10.20.30, 45.6.7.8',
    ])->assertForbidden();
});

test('con lista cargada y sin cadena de proxies, no pasa', function () {
    /*
    | ⚠️ **No saber desde dónde llega es un no, no un «cualquiera».** Es el caso de que la
    | aplicación deje de estar detrás de un proxy, o de que alguien cambie la configuración:
    | el control se cierra y se nota, en lugar de quedar abierto y parecer puesto. La lista
    | vacía sigue siendo el único camino que deja pasar todo.
    */
    laLecturaMasBarata(credencialDe(unaCuentaConIps(['181.10.20.30'])))
        ->assertForbidden();
});

test('si la cabecera de Cloudflare y la cadena no coinciden, no pasa', function () {
    /*
    | ⚠️ **La documentación de Cloudflare NO dice que reemplace una `CF-Connecting-IP`
    | enviada por el cliente.** Dice explícitamente que reemplaza `Accept-Encoding` y
    | `X-Forwarded-Proto`, y de ésta no dice nada: que la reemplace es algo que todo el mundo
    | da por sabido, y un control de seguridad no se apoya en eso. Así que se usa para
    | comprobar la cadena, y si discrepan no se elige ninguna.
    */
    $cuenta = unaCuentaConIps(['181.10.20.30']);

    laLecturaMasBarata(credencialDe($cuenta), [
        'X-Forwarded-For' => '45.6.7.8',
        IpDeQuienLlama::CABECERA_DE_CLOUDFLARE => '181.10.20.30',
    ])->assertForbidden();
});

test('cuántas entradas sobran a la derecha es configuración, no adivinanza', function () {
    /*
    | ⚠️ Es el único dato de infraestructura que esto necesita, y por eso está en
    | `config/api.php` con cómo se mide. Si entre Cloudflare y la aplicación hay un
    | balanceador que también agrega su entrada, la de Cloudflare deja de ser la última.
    */
    $cuenta = unaCuentaConIps(['181.10.20.30']);
    $cadena = ['X-Forwarded-For' => '9.9.9.9, 181.10.20.30, 172.70.1.1'];

    // Con 0, la última de la cadena es la del balanceador y no coincide con la lista.
    config()->set('api.proxies_despues_de_cloudflare', 0);
    laLecturaMasBarata(credencialDe($cuenta), $cadena)->assertForbidden();

    config()->set('api.proxies_despues_de_cloudflare', 1);
    laLecturaMasBarata(credencialDe($cuenta), $cadena)->assertNotFound();
});

test('y el valor por omisión de la configuración es el que el código supone', function () {
    // Si alguien lo cambia en `config/api.php` sin medirlo en producción, falla acá.
    expect(IpDeQuienLlama::proxiesDespuesDeCloudflare())->toBe(0);
});

// ------------------------------------------------------------------- el registro

test('el rechazo queda registrado con la IP, la cadena y qué credencial era', function () {
    /*
    | ⚠️ **Es lo único que distingue «se mudaron de servidor» de «alguien más tiene el
    | token»**, que son el caso aburrido y el caso grave con la misma pinta. Y la cadena
    | entera va porque es la única forma de medir `api.proxies_despues_de_cloudflare`: sin
    | ese número el control no deja pasar a nadie, y esta línea es dónde se lee.
    */
    Log::spy();

    $cuenta = unaCuentaConIps(['181.10.20.30']);

    laLecturaMasBarata(credencialDe($cuenta), cadenaDeCloudflare('45.6.7.8'))->assertForbidden();

    Log::shouldHaveReceived('warning')
        ->withArgs(function (string $mensaje, array $datos) use ($cuenta): bool {
            return $mensaje === 'Credencial de API usada desde una IP que no está en la lista'
                && $datos['cuenta_id'] === $cuenta->id
                && $datos['ip'] === '45.6.7.8'
                && $datos['token_nombre'] === 'Pruebas'
                && $datos['token_id'] !== null
                && $datos['x_forwarded_for'] === ['45.6.7.8']
                && $datos['cf_connecting_ip'] === '45.6.7.8'
                && $datos['proxies_despues_de_cloudflare'] === 0;
        })
        ->once();
});

test('y no se registra nada cuando la IP está en la lista', function () {
    // Un registro que avisa de lo normal se deja de leer.
    Log::spy();

    laLecturaMasBarata(credencialDe(unaCuentaConIps(['181.10.20.30'])), cadenaDeCloudflare('181.10.20.30'))
        ->assertNotFound();

    Log::shouldNotHaveReceived('warning');
});

// ------------------------------------------------------- la puerta sigue estando antes

test('sin credencial no se llega ni a mirar la lista', function () {
    /*
    | ⚠️ El middleware va DESPUÉS de `auth:sanctum`, así que un 401 tiene que seguir siendo un
    | 401: la lista es de la cuenta y sin cuenta no hay lista. Puesto antes, dejaría pasar
    | todo en silencio.
    */
    unaCuentaConIps(['181.10.20.30']);

    test()->getJson('/api/clientesapi/pedidos/999999')->assertUnauthorized();
});

test('la lista de una cuenta no es la de otra', function () {
    $conLista = unaCuentaConIps(['181.10.20.30']);

    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);
    $sinLista = User::factory()->create(['rol_id' => $rol->id, 'email' => 'otra@example.test']);

    $desdeAfuera = cadenaDeCloudflare('45.6.7.8');

    laLecturaMasBarata(credencialDe($conLista), $desdeAfuera)->assertForbidden();
    laLecturaMasBarata(credencialDe($sinLista), $desdeAfuera)->assertNotFound();
});

// ------------------------------------------------------- lo que la columna puede guardar

test('la base no acepta una lista vacía, para que «sin lista» se diga de una sola forma', function () {
    // El CHECK de la migración. Sin él, `[]` y null significarían lo mismo y el día que una
    // comprobación pregunte por uno y otra por el otro, una de las dos se equivoca.
    expect(fn () => DB::statement(
        "UPDATE users SET ips_api_permitidas = '[]'::jsonb WHERE id = ".unaCuentaConIps(null)->id
    ))->toThrow(QueryException::class);
});

test('normalizar deja una lista o null, nunca un arreglo vacío', function (?string $texto, ?array $esperado) {
    expect(IpsPermitidas::normalizar($texto))->toBe($esperado);
})->with([
    'null' => [null, null],
    'vacío' => ['', null],
    'sólo espacios y saltos' => ["  \n\n  ", null],
    'una por línea' => ["181.10.20.30\n45.6.7.8", ['181.10.20.30', '45.6.7.8']],
    'separadas por comas' => ['181.10.20.30, 45.6.7.8', ['181.10.20.30', '45.6.7.8']],
    'repetidas una vez' => ["181.10.20.30\n181.10.20.30", ['181.10.20.30']],
    // No se reordena: el orden es el que escribió la persona.
    'sin reordenar' => ["45.6.7.8\n181.10.20.30", ['45.6.7.8', '181.10.20.30']],
]);

test('qué entrada se acepta como IP o rango', function (string $entrada, bool $valida) {
    expect(IpsPermitidas::esValida($entrada))->toBe($valida);
})->with([
    'una IPv4' => ['181.10.20.30', true],
    'un rango IPv4' => ['181.10.20.0/24', true],
    'el rango de una sola' => ['181.10.20.30/32', true],
    'una IPv6' => ['2800:a4:1234::1', true],
    'un rango IPv6' => ['2800:a4:1234::/48', true],
    // ⚠️ Un prefijo más largo que la familia es una línea que no coincide con nada: parece
    // cargada y no autoriza a nadie.
    'un prefijo imposible en v4' => ['181.10.20.0/33', false],
    'un prefijo imposible en v6' => ['2800:a4::/129', false],
    'un prefijo que no es número' => ['181.10.20.0/x', false],
    'un nombre de host' => ['servidor.example.com', false],
    'una IPv4 incompleta' => ['181.10.20', false],
    'vacío' => ['', false],
]);
