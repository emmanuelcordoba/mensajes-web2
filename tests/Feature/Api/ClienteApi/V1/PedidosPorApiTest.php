<?php

use App\Http\Requests\Api\ClienteApi\V1\PeticionDeLaApi;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\LogEstadoPedido;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\Cotizador;
use App\Services\CredencialDeIntegracion;
use App\Services\GoogleMaps;
use App\Support\Monto;
use App\Support\Paquete;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/*
| La API de integración: un tercero cotiza un viaje y da de alta un pedido.
|
| ⚠️ **No tiene tráfico desde el 2021-12-02** —76 pedidos en total, ninguno en casi cuatro
| años, una sola cuenta con el rol (DEP-3)—, así que acá no hay un cliente publicado que
| imponga la forma. Lo que estos tests fijan no es un contrato heredado: es que el precio no se
| pueda fijar desde afuera, que una dirección equivocada no se cotice, y que la caída de Google
| no le haga perder el alta a nadie.
|
| ⚠️ Google se simula con `Http::fake`. Las tres llamadas de una cotización —dos
| geocodificaciones y una ruta— se distinguen por la URL.
*/

function unaCuentaDeApi(): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);

    return User::factory()->create(['rol_id' => $rol->id, 'email' => 'integracion@example.test']);
}

/**
 * Una peticion ya autenticada con una credencial de verdad.
 *
 * ⚠️ **Y no con `actingAs(..., 'sanctum')`, que es lo que hacia.** El middleware de
 * permisos de Sanctum exige un token real: `actingAs` con el guard sanctum no deja
 * ninguno —`currentAccessToken()` es null— y la peticion muere en 401 antes de llegar al
 * controlador. Usar la credencial de verdad ademas ejercita lo que un tercero va a usar.
 *
 * @param  list<string>|null  $permisos  Null son todos los que existen.
 */
function conCredencial(?User $cuenta = null, ?array $permisos = null): TestCase
{
    $cuenta ??= unaCuentaDeApi();
    $permisos ??= array_keys(CredencialDeIntegracion::PERMISOS);

    $credencial = (new CredencialDeIntegracion)->emitir($cuenta, 'Pruebas', $permisos);

    /*
    | ⚠️ **Sin esto, dos peticiones seguidas con credenciales de cuentas distintas se
    | autentican las dos como la primera.** En una prueba de feature las peticiones comparten
    | la instancia de la aplicacion y el guard se queda con el usuario que resolvio, asi que
    | el token de la segunda no se mira: la prueba pasa en verde comprobando otra cosa. Va
    | aca, en el helper, para que ninguna prueba nueva tenga que acordarse.
    */
    app('auth')->forgetGuards();

    return test()->withToken($credencial->plainTextToken);
}

function laTarifaDeLaApi(): void
{
    $valores = [
        'COSTO_MINIMO' => '3000',
        'COSTO_POR_KM' => '500',
        'COSTO_TARIFA_LARGA' => '600',
        'COSTO_RETORNO' => '1000',
        'COSTO_GARANTIA' => '200',
        'TIEMPO_DE_DEMORA' => '30 a 45 minutos',
    ];

    foreach ($valores as $nombre => $valor) {
        Configuracion::query()->updateOrCreate(
            ['nombre' => $nombre],
            [
                'titulo' => $nombre,
                'tipo' => $nombre === 'TIEMPO_DE_DEMORA' ? Configuracion::TIPO_TEXTO : Configuracion::TIPO_NUMERO,
                'valor' => $valor,
            ],
        );
    }
}

/** Un resultado de geocodificación, con la localidad y la provincia que decidan la cobertura. */
function unaGeocodificacion(
    string $localidad = 'San Miguel de Tucumán',
    string $provincia = 'Tucumán',
    bool $parcial = false,
    string $direccion = 'San Luis 312, San Miguel de Tucumán, Tucumán, Argentina',
): array {
    return [
        'status' => 'OK',
        'results' => [[
            'formatted_address' => $direccion,
            'place_id' => 'ChIJ'.md5($direccion.$localidad),
            'partial_match' => $parcial,
            'geometry' => ['location' => ['lat' => -26.83, 'lng' => -65.2]],
            'address_components' => [
                ['long_name' => $localidad, 'types' => ['locality', 'political']],
                ['long_name' => $provincia, 'types' => ['administrative_area_level_1', 'political']],
            ],
        ]],
    ];
}

function unaRuta(int $metros = 3_000): array
{
    return [
        'status' => 'OK',
        'routes' => [['legs' => [['distance' => ['value' => $metros]]]]],
    ];
}

/**
 * Las tres llamadas de una cotización que sale bien.
 *
 * ⚠️ La secuencia termina con `whenEmpty` y no se agota nunca: un test puede cotizar dos
 * veces, y `Http::fake` llamado de nuevo ACUMULA stubs en vez de reemplazarlos —el primero,
 * ya vacío, seguiría atendiendo y la cotización caería en 503 sin que el test diga por qué—.
 */
function googleContesta(?array $origen = null, ?array $destino = null, ?array $ruta = null): void
{
    $delOrigen = $origen ?? unaGeocodificacion();
    $delDestino = $destino ?? unaGeocodificacion();

    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::sequence()
            ->push($delOrigen)
            ->push($delDestino)
            ->whenEmpty(Http::response($delDestino)),
        GoogleMaps::DIRECTIONS.'*' => Http::response($ruta ?? unaRuta()),
    ]);
}

/** El cuerpo con los dos extremos como texto. */
function elViaje(array $cambios = []): array
{
    return array_merge([
        'direccion_origen' => 'San Luis 312',
        'localidad_origen' => 'San Miguel de Tucumán',
        'direccion_destino' => 'Muñecas 500',
        'localidad_destino' => 'San Miguel de Tucumán',
    ], $cambios);
}

/** Y el del alta, que además nombra a las dos personas. */
function elAlta(array $cambios = []): array
{
    return array_merge(elViaje(), [
        'origen' => 'Panadería La Esquina',
        'destino' => 'Ana Gómez',
        'destino_telefono' => '3815551234',
    ], $cambios);
}

beforeEach(function () {
    laTarifaDeLaApi();
    config(['services.google.maps_servidor' => 'una-clave-de-servidor']);
});

// -------------------------------------------------------------------- cotizar

test('a trip is quoted with the distance Google measured', function () {
    googleContesta(ruta: unaRuta(3_000));

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue()
        ->and($respuesta->json('distancia'))->toBe(3_000)
        ->and($respuesta->json('costo'))->toBeString()
        ->and($respuesta->json('tiempo_de_demora'))->toBe('30 a 45 minutos');
});

test('the quote uses the same tariff as everything else', function () {
    // Una tarifa, tres lectores: el mostrador, la app de clientes y esto.
    googleContesta(ruta: unaRuta(3_000));

    $cuenta = unaCuentaDeApi();

    $peticion = conCredencial($cuenta);

    $simple = $peticion
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->json('costo');

    $conRetorno = $peticion
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje(['retorno_origen' => true]))
        ->json('costo');

    expect(bccomp($conRetorno, $simple, 2))->toBe(1);
});

test('a trip costs three calls to Google, and that is why', function () {
    // ⚠️ Dos geocodificaciones y una ruta: validar la cobertura necesita provincia y
    // localidad, y eso sólo viene en los `address_components` del Geocoding API.
    googleContesta();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();

    Http::assertSentCount(3);
});

test('coordinates are still reverse geocoded, because coverage needs the locality', function () {
    googleContesta();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', [
            'origen_lat' => -26.83,
            'origen_lng' => -65.2,
            'destino_lat' => -26.81,
            'destino_lng' => -65.22,
        ])
        ->assertOk();

    // Y las coordenadas mandadas mandan: se rutea por ellas y no por el placeId que Google
    // devolvió cerca.
    Http::assertSent(fn ($peticion): bool => ! str_contains($peticion->url(), 'place_id')
        || ! str_starts_with($peticion->url(), GoogleMaps::DIRECTIONS));
});

test('the language is pinned, because coverage compares the province by name', function () {
    // ⚠️ Sin `language=es` Google elige el idioma por su cuenta y la misma provincia vuelve
    // como «Tucumán Province»: una dirección válida quedaría fuera de cobertura por una
    // diferencia de texto.
    googleContesta();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();

    Http::assertSent(fn ($peticion): bool => ! str_starts_with($peticion->url(), GoogleMaps::GEOCODING)
        || str_contains($peticion->url(), 'language=es'));
});

// --------------------------------------------------- lo que no se cotiza, y por qué

test('each refusal says what to fix', function (array $falso, string $esperado) {
    Http::fake($falso);

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertStatus(422);

    expect($respuesta->json('error'))->toContain($esperado);
})->with([
    'no se encontró la dirección' => [
        fn () => [GoogleMaps::GEOCODING.'*' => Http::response(['status' => 'ZERO_RESULTS', 'results' => []])],
        'No se pudo ubicar la dirección de origen.',
    ],
    'es ambigua' => [
        fn () => [GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(parcial: true))],
        'es ambigua',
    ],
    'fuera de la provincia' => [
        fn () => [GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(provincia: 'Salta'))],
        'fuera del área de cobertura',
    ],
    'otra localidad que la declarada' => [
        fn () => [GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(localidad: 'Yerba Buena'))],
        'no existe en San Miguel de Tucumán: se encontró en Yerba Buena.',
    ],
]);

test('an address in another locality is refused even when both are covered', function () {
    // ⚠️ Es el control que le da sentido a pedir la localidad; sin él el campo es decorativo.
    // Comprobado contra la API real: «Av. Alberdi 500, Tafí Viejo» vuelve ubicada en San
    // Miguel de Tucumán con `partial_match` en false —Google no avisa nada—. Las dos están
    // cubiertas: se cotizaría un viaje y el cadete recibiría otra dirección.
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(localidad: 'Tafí Viejo')),
        GoogleMaps::DIRECTIONS.'*' => Http::response(unaRuta()),
    ]);

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertStatus(422);
});

test('a locality outside the coverage never reaches the network', function () {
    // Una localidad que no atendemos se rechaza en la validación, sin gastar una llamada
    // facturada. Y el error dice cuáles se aceptan, que es lo que un consumidor externo
    // necesita.
    Http::fake();

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje(['localidad_origen' => 'La Cocha']))
        ->assertStatus(422);

    expect($respuesta->json('error.localidad_origen.0'))->toContain('Yerba Buena');

    Http::assertNothingSent();
});

test('without an address and without coordinates it says how to send one', function () {
    Http::fake();

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', ['direccion_destino' => 'Muñecas 500', 'localidad_destino' => 'Yerba Buena'])
        ->assertStatus(422);

    expect($respuesta->json('error.direccion_origen.0'))
        ->toContain('mandá direccion_origen y localidad_origen, o origen_lat y origen_lng');
});

test('an address without its locality is refused', function () {
    Http::fake();

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje(['localidad_origen' => null]))
        ->assertStatus(422);

    expect($respuesta->json('error.localidad_origen.0'))->toContain('obligatoria junto con direccion_origen');
});

test('no route between the two points is not a price of zero', function () {
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion()),
        GoogleMaps::DIRECTIONS.'*' => Http::response(['status' => 'ZERO_RESULTS', 'routes' => []]),
    ]);

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertStatus(422)
        ->assertJsonPath('error', 'No se encontró una ruta entre las dos direcciones.');
});

// ------------------------------------------------------- cuando Google no está

test('quoting answers 503 when the map service is down, because there is nothing to fall back to', function () {
    Http::fake(fn () => throw new RuntimeException('se cortó la red'));

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertStatus(503)
        ->assertJsonPath('error', 'El servicio de cotización no está disponible en este momento.');
});

test('without any key nothing goes out, and it is reported as unavailable', function () {
    // Sin clave no se sale a la red: una llamada sin `key` sólo gastaría la espera para que
    // Google conteste REQUEST_DENIED.
    config(['services.google.maps_servidor' => null]);
    Http::fake();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertStatus(503);

    Http::assertNothingSent();
});

test('the server key falls back to the browser one', function () {
    // ⚠️ Esta caída es lo que permite desplegar con la única clave que ya existe, igual que el
    // sistema viejo. Si se saca, el síntoma en producción es que cotizar contesta 503 y las
    // altas entran sin precio —y nada en los tests lo diría—, así que se mira el archivo de
    // config de verdad y no el valor ya resuelto.
    //
    // Conviene igual que sean dos claves: con una sola para el navegador y el servidor no se
    // le puede poner ninguna restricción de aplicación, porque Google deja elegir una sola y
    // dominio e IP son incompatibles. Pero eso es una mejora de la consola de Google, no un
    // requisito para que esto funcione.
    // ⚠️ Se escribe en `$_SERVER` y no con `putenv`: el repositorio de entorno de Laravel lee
    // primero ese adaptador, así que una clave que ya venga del `.env` le ganaría al `putenv`
    // y el test compararía contra la clave REAL —que terminaría impresa en el mensaje de
    // fallo—. Las dos se ponen a un valor de juguete por eso mismo.
    $previas = [];

    foreach (['GOOGLE_MAPS_SERVER_KEY', 'GOOGLE_MAPS_KEY'] as $nombre) {
        $previas[$nombre] = [$_SERVER[$nombre] ?? null, $_ENV[$nombre] ?? null];
        unset($_SERVER[$nombre], $_ENV[$nombre]);
        putenv($nombre);
    }

    try {
        $_SERVER['GOOGLE_MAPS_KEY'] = $_ENV['GOOGLE_MAPS_KEY'] = 'la-del-navegador';

        /** @var array{google: array{maps_servidor: string|null}} $config */
        $config = require base_path('config/services.php');

        expect($config['google']['maps_servidor'])->toBe('la-del-navegador');
    } finally {
        foreach ($previas as $nombre => [$servidor, $entorno]) {
            unset($_SERVER[$nombre], $_ENV[$nombre]);

            if ($servidor !== null) {
                $_SERVER[$nombre] = $servidor;
            }

            if ($entorno !== null) {
                $_ENV[$nombre] = $entorno;
            }
        }
    }
});

test('the order is still created when the map service is down, without a price', function () {
    // ⚠️ Que el proveedor de mapas esté caído no le hace perder el alta al consumidor: el
    // pedido entra sin precio y en «Sin asignar» para que lo cotice una persona. Degrada el
    // servicio en vez de cortarlo, y por eso acá no hay 503.
    Http::fake(fn () => throw new RuntimeException('se cortó la red'));

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->valor)->toBeNull()
        ->and($pedido->estado)->toBe(Pedido::ESTADO_SIN_ASIGNAR)
        // La dirección se guarda igual, con el texto que mandó el consumidor.
        ->and($pedido->direccion)->toBe('San Luis 312, San Miguel de Tucumán');
});

// ----------------------------------------------------------------------- el alta

test('the order is created already quoted, and in the waiting list', function () {
    googleContesta(ruta: unaRuta(3_000));

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue()
        ->and($respuesta->json('distancia'))->toBe(3_000);

    $pedido = Pedido::query()->sole();

    expect($pedido->valor)->not->toBeNull()
        // ⚠️ NO «Cotizado»: en este sistema eso significa «se espera que el CLIENTE lo
        // acepte desde la app», y un pedido de esta API no tiene cliente, así que nadie
        // podría aceptarlo nunca y quedaría fuera de la lista de espera para siempre.
        ->and($pedido->estado)->toBe(Pedido::ESTADO_ACEPTADO)
        ->and($pedido->plataforma_origen)->toBe(Pedido::PLATAFORMA_API)
        ->and($pedido->cliente_id)->toBeNull()
        ->and($pedido->numero)->toBeInt()
        ->and(LogEstadoPedido::query()->where('pedido_id', $pedido->id)->count())->toBe(1);
});

test('the two people land in the two columns whose names do not say so', function () {
    googleContesta();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    $pedido = Pedido::query()->sole();

    // `nombre_cliente` es de quién sale el envío y `responsable` quién lo recibe. La API los
    // llama `origen` y `destino`, que es lo que son.
    expect($pedido->nombre_cliente)->toBe('Panadería La Esquina')
        ->and($pedido->responsable)->toBe('Ana Gómez')
        ->and($pedido->telefono)->toBe('3815551234');
});

test('a cost sent by the consumer is ignored', function () {
    // ⚠️ El precio NO se recibe nunca: se calcula con el mismo cálculo que el endpoint de
    // cotización. Es la diferencia con el alta de la app de clientes, que acepta el `costo`
    // del teléfono y lo guarda sin contrastarlo (COT-1).
    googleContesta(ruta: unaRuta(3_000));

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta(['costo' => '1']))
        ->assertOk();

    expect(Pedido::query()->sole()->valor)->not->toBe('1.00');
});

test('nothing is created when the address does not serve', function () {
    // Se cotiza ANTES de crear nada: una dirección fuera de cobertura tiene que rebotar sin
    // dejar un pedido a medias en la base.
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(provincia: 'Salta')),
    ]);

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertStatus(422);

    expect(Pedido::query()->count())->toBe(0);
});

test('an order by coordinates stores the address Google returned', function () {
    // Un par de números no le sirve a nadie en la calle.
    googleContesta(origen: unaGeocodificacion(direccion: 'Av. Aconquija 1200, Yerba Buena, Tucumán'),
        destino: unaGeocodificacion());

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', [
            'origen' => 'Un comercio',
            'destino' => 'Alguien',
            'origen_lat' => -26.83,
            'origen_lng' => -65.2,
            'destino_lat' => -26.81,
            'destino_lng' => -65.22,
        ])
        ->assertOk();

    expect(Pedido::query()->sole()->direccion)->toBe('Av. Aconquija 1200, Yerba Buena, Tucumán');
});

test('the order keeps the point the quote already resolved, for free', function () {
    // ⚠️ Acá no cuesta ninguna llamada más: la cotización devuelve las ubicaciones ya
    // resueltas —por eso las devuelve— así que guardar las coordenadas y el `place_id` sale
    // gratis. Es lo que después deja ubicar el pedido en un mapa sin volver a geocodificar.
    googleContesta(
        origen: unaGeocodificacion(localidad: 'Yerba Buena', direccion: 'Av. Aconquija 1200'),
        destino: unaGeocodificacion(),
    );

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'localidad_origen' => 'Yerba Buena',
            'direccion_origen' => 'Av. Aconquija 1200',
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->origen()->lat)->toBe(-26.83)
        ->and($pedido->origen()->lon)->toBe(-65.2)
        ->and($pedido->origen()->place_id)->not->toBeNull()
        // ⚠️ La localidad es la que devolvió GOOGLE, que de las dos es la verificada: la que
        // declaró el consumidor tiene que coincidir para llegar hasta acá, y el control de eso
        // está en `CotizacionDeViaje`.
        ->and($pedido->origen()->localidad)->toBe('Yerba Buena')
        ->and($pedido->destino()->localidad)->toBe('San Miguel de Tucumán');

    // ⚠️ Y calle y depto quedan en null, que no es un olvido: esta API recibe la dirección como
    // un texto libre y no tiene campo de depto, así que no hay de dónde sacar una «calle y
    // altura» de 40 sin cortar a ciegas. El texto completo está en `direccion`.
    expect($pedido->origen()->calle_altura)->toBeNull()
        ->and($pedido->origen()->depto)->toBeNull()
        ->and($pedido->origen()->comoTexto())->toBeNull();
});

test('an order by coordinates keeps the coordinates and no place id', function () {
    googleContesta();

    conCredencial()
        ->postJson('/api/clientesapi/pedidos', [
            'origen' => 'Un comercio',
            'destino' => 'Alguien',
            'origen_lat' => -26.83,
            'origen_lng' => -65.2,
            'destino_lat' => -26.81,
            'destino_lng' => -65.22,
        ])
        ->assertOk();

    $pedido = Pedido::query()->sole();

    // ⚠️ Las coordenadas que mandó el consumidor manda, y el `place_id` se descarta a
    // propósito: `geocodificarCoordenadas()` lo tira porque rutear por él movería el extremo al
    // lugar que Google encontró cerca. Un punto sin `place_id` igual es un punto, y por eso la
    // regla de `ParadaPedido::ponerElPunto()` no exige los tres juntos.
    expect($pedido->origen()->lat)->toBe(-26.83)
        ->and($pedido->origen()->lon)->toBe(-65.2)
        ->and($pedido->origen()->place_id)->toBeNull()
        ->and($pedido->origen()->comoUbicacion()->comoParametro())->toBe('-26.83,-65.2');
});

test('an order created while the map was down gets no stops at all', function () {
    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response('', 500)]);

    // El alta no se pierde —eso ya está probado más arriba— y el pedido queda sin recorrido,
    // que es el mismo estado que uno del panel.
    conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    $pedido = Pedido::query()->sole();

    // ⚠️ **Cero paradas, no dos paradas vacías.** Por este camino no hay `calle_altura` —la API
    // recibe un texto libre de 255— así que sin la respuesta de Google no queda nada que
    // escribir, y una fila toda nula no se distinguiría de no tener parada. Es la ventaja
    // concreta de la tabla sobre las columnas: el pedido no paga filas por datos que no tiene.
    expect($pedido->paradas)->toBeEmpty()
        ->and($pedido->origen())->toBeNull()
        ->and($pedido->destino())->toBeNull()
        // Pero el texto sí: el cadete tiene que poder ir.
        ->and($pedido->direccion)->toBe('San Luis 312, San Miguel de Tucumán');
});

test('the order that comes back carries what a consumer needs to follow it', function () {
    googleContesta();

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    expect($respuesta->json('pedido'))
        ->toHaveKeys(['id', 'numero', 'estado', 'origen', 'direccion_origen', 'destino', 'costo'])
        // ⚠️ El sistema viejo devuelve el modelo entero. Quién lo lleva es un dato interno.
        ->and($respuesta->json('pedido'))->not->toHaveKey('cadete_id')
        ->and($respuesta->json('pedido'))->not->toHaveKey('user_id');
});

test('the address text is capped by what the column leaves over', function () {
    // El tope se calcula a partir de la localidad más larga, así que agregar una localidad a
    // la cobertura no puede dejar pasar un valor que la columna después trunque.
    Http::fake();

    $largo = PeticionDeLaApi::largoMaximoDeDireccion();

    expect($largo)->toBeLessThan(255);

    conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje([
            'direccion_origen' => str_repeat('a', $largo + 1),
        ]))
        ->assertStatus(422);
});

// ---------------------------------------------------------------- los permisos

test('a credential that can only quote cannot create', function () {
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta, [CredencialDeIntegracion::COTIZAR])
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();

    conCredencial($cuenta, [CredencialDeIntegracion::COTIZAR])
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertForbidden();

    expect(Pedido::query()->count())->toBe(0);
});

test('and one that can only create cannot quote', function () {
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta, [CredencialDeIntegracion::CREAR])
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertForbidden();

    conCredencial($cuenta, [CredencialDeIntegracion::CREAR])
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();
});

test('the two dots in a permission name are not the middleware separator', function () {
    /*
    | ⚠️ Esto parece un error al leerlo: `permisos:pedidos:crear` tiene dos veces el
    | caracter que separa un middleware de sus parametros. Laravel parte en el PRIMERO nada
    | mas, asi que el parametro llega entero. Si alguna vez partiera en todos, el middleware
    | pediria los permisos `pedidos` Y `crear` —ninguno existe— y TODA credencial se
    | quedaria afuera. Esta prueba mira la ruta y no una respuesta, para que el motivo quede
    | escrito donde se lo busca.
    */
    $ruta = Route::getRoutes()->getByName('api.cliente-api.v1.pedidos.store');

    expect($ruta)->not->toBeNull()
        ->and($ruta->middleware())->toContain('permisos:'.CredencialDeIntegracion::CREAR)
        ->and(CredencialDeIntegracion::CREAR)->toContain(':');
});

test('a credential of another account does not open this one', function () {
    googleContesta();
    unaCuentaDeApi();

    // Otra cuenta de integracion, con su propia credencial completa.
    $otra = User::factory()->create([
        'rol_id' => Rol::query()->where('rol', Rol::CLIENTE_API)->value('id'),
        'email' => 'otra-integracion@example.test',
    ]);

    // Entra, porque tambien es `cliente_api`: lo que esta prueba fija es que el pedido
    // queda a nombre de QUIEN lo mando, no de la primera cuenta.
    conCredencial($otra)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    expect(Pedido::query()->sole()->user_id)->toBe($otra->id);
});

test('rotating a credential leaves the old token out, over HTTP', function () {
    /*
    | ⚠️ Que la fila vieja ya no esté lo fija el test del servicio; esto comprueba lo que de
    | verdad le pasa al tercero que todavía tiene el token anterior en su configuración:
    | **401 en la próxima llamada**. Es la mitad incómoda de rotar, y es lo que hay que
    | avisarle antes de apretar el botón.
    */
    googleContesta();
    $cuenta = unaCuentaDeApi();
    $servicio = new CredencialDeIntegracion;

    $vieja = $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::COTIZAR]);

    test()->withToken($vieja->plainTextToken)
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();

    $nueva = $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::COTIZAR]);

    /*
    | ⚠️ **Sin esto la prueba pasa en verde y no comprueba nada.** En una prueba de feature
    | las peticiones comparten la misma instancia de la aplicación, y el guard se queda con
    | el usuario que resolvió en la primera: el token revocado seguía contestando 200 acá
    | aunque su fila ya no existía. Verificado contra el servidor de verdad —con la
    | credencial rotada, 401— antes de agregar esta línea, para no estar tapando un defecto.
    */
    app('auth')->forgetGuards();

    test()->withToken($vieja->plainTextToken)
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertUnauthorized();

    test()->withToken($nueva->plainTextToken)
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertOk();
});

test('without any credential there is no way in', function () {
    Http::fake();

    // ⚠️ Un token inventado no da 403 sino 401: no hay token, no hay cuenta, y el guard
    // corta antes de que haya rol o permiso que mirar.
    test()->withToken('1|nodeberiaservir')
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertUnauthorized();
});

// --------------------------------------- a quién se le factura el pedido (5/7)

/*
| El cliente del pedido.
|
| ⚠️ **Hasta API 5/7 un pedido de esta API no tenía cliente: `cliente_id` quedaba en null a
| propósito.** Medido el 2026-11-26: de los 76 pedidos `api` que existen, 7 tienen cliente y
| 69 no. Mientras la API no tuvo tráfico no molestó; con un tercero productivo sí, porque sus
| pedidos no salen en ningún reporte por cliente y no hay dónde atar la facturación.
|
| ⚠️ **Lo decide la credencial, no el cuerpo.** El tercero no elige a quién imputar. Si
| viniera en el cuerpo habría que decidir y validar quién puede imputarle a quién, o un
| tercero carga pedidos a nombre de otro comercio.
*/

test('the order is billed to the client of the account that loaded it', function () {
    googleContesta();

    $cliente = Cliente::factory()->create(['nombre' => 'Farmacia del Centro']);
    $cuenta = unaCuentaDeApi();
    $cuenta->cliente_asignado_id = $cliente->id;
    $cuenta->save();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    expect(Pedido::query()->sole()->cliente_id)->toBe($cliente->id);
});

test('and the body cannot choose another client', function () {
    // ⚠️ Mandarlo no es un error de validación: es un campo que esta API no tiene, así que
    // se ignora igual que el `costo`. Lo que importa es que NO se use.
    googleContesta();

    $mio = Cliente::factory()->create();
    $ajeno = Cliente::factory()->create();
    $cuenta = unaCuentaDeApi();
    $cuenta->cliente_asignado_id = $mio->id;
    $cuenta->save();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'cliente_id' => $ajeno->id,
            'cliente' => $ajeno->id,
        ]))
        ->assertOk();

    expect(Pedido::query()->sole()->cliente_id)->toBe($mio->id);
});

test('two integrations bill to their own clients', function () {
    googleContesta();

    $unCliente = Cliente::factory()->create();
    $otroCliente = Cliente::factory()->create();

    $una = unaCuentaDeApi();
    $una->cliente_asignado_id = $unCliente->id;
    $una->save();

    $otra = User::factory()->create([
        'rol_id' => Rol::query()->where('rol', Rol::CLIENTE_API)->value('id'),
        'email' => 'otra-facturacion@example.test',
        'cliente_asignado_id' => $otroCliente->id,
    ]);

    conCredencial($una)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();
    conCredencial($otra)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    expect(Pedido::query()->orderBy('id')->pluck('cliente_id')->all())
        ->toBe([$unCliente->id, $otroCliente->id]);
});

test('an account with no client still gets its order in', function () {
    /*
    | ⚠️ Para una cuenta nueva ya no puede pasar —el panel lo exige— pero sí en las cuatro
    | cuentas `cliente_api` que venían de antes. Perder el alta sería peor que no saber a
    | quién facturarle: el pedido entra con `cliente_id` en null, igual que el 57% de los
    | pedidos del sistema.
    */
    googleContesta();
    $cuenta = unaCuentaDeApi();

    expect($cuenta->cliente_asignado_id)->toBeNull();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    expect(Pedido::query()->sole()->cliente_id)->toBeNull();
});

test('the integration account itself never enters the client app', function () {
    // La cuenta del tercero tiene rol `cliente_api`, que no entra a los endpoints de la app
    // de clientes: eso lo fija SEC-13 y el `cliente_id` nuevo no lo cambia.
    googleContesta();

    $cliente = Cliente::factory()->create();
    $cuenta = unaCuentaDeApi();
    $cuenta->cliente_asignado_id = $cliente->id;
    $cuenta->save();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    conCredencial($cuenta)->getJson('/api/clientesapp/getpedidos')->assertForbidden();
});

test('but the owner of that client does see them in the app, and that is on purpose', function () {
    /*
    | ⚠️ **La tarjeta daba por sentado lo contrario, y era falso.** Decía que la app de
    | clientes no ve estos pedidos porque la cuenta del tercero tiene rol `cliente_api` y no
    | entra a esos endpoints. Es cierto de ESA cuenta, pero no del dueño del cliente: la app
    | lista por `cliente_id` —`PedidoDelClienteApp::suyos()`— y desde API 5/7 el pedido lo
    | tiene. Medido, no leído.
    |
    | **Se decidió el 2026-11-28 dejarlo unificado**, porque es la misma empresa y esos
    | pedidos son suyos: esconderle al dueño lo que es de él sería peor, y cambiaría el
    | significado de «mis pedidos» en una app publicada.
    |
    | ⚠️ **Y arrastra una consecuencia que hay que documentar** (API 7/7): un pedido de la API
    | nace `Aceptado`, que está en `ESTADOS_QUE_EL_CLIENTE_PUEDE_CANCELAR`, así que **desde el
    | teléfono se puede cancelar un pedido que el sistema del tercero creó**. No es un agujero
    | —es la misma entidad con dos canales— pero el tercero se entera recién cuando consulta
    | el estado, así que su integración tiene que estar preparada para ver un pedido
    | «Cancelado» que él no canceló.
    */
    googleContesta();

    $cliente = Cliente::factory()->create();
    $cuenta = unaCuentaDeApi();
    $cuenta->cliente_asignado_id = $cliente->id;
    $cuenta->save();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    $rolApp = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);
    $delTelefono = User::factory()->create(['rol_id' => $rolApp->id, 'email' => 'suya@example.test']);
    $cliente->user_id = $delTelefono->id;
    $cliente->save();

    app('auth')->forgetGuards();

    $respuesta = test()->actingAs($delTelefono, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    expect($respuesta->json('pedidos'))->toHaveCount(1)
        ->and($respuesta->json('pedidos.0.numero'))->toBe(Pedido::query()->sole()->numero);

    // Y lo puede cancelar, que es la mitad incómoda de la decisión.
    expect(Pedido::query()->sole()->loPuedeCancelarElCliente())->toBeTrue();
});

// ------------------------------------------------- qué lleva el paquete (6/7)

/*
| Los tres campos que el alta recibía y tiraba.
|
| ⚠️ **Medido el 2026-11-26: mandando `tipo_paquete`, `peso_paquete` y `valor_declarado` el
| alta contestaba 200 y los tres quedaban en null.** No se validaban ni se rechazaban: se
| descartaban. La app de clientes sí los manda y los guarda, así que **un pedido de la API
| llegaba al cadete sin decir qué iba a llevar ni cuánto pesaba**, y el consumidor creía
| haberlo mandado.
*/

test('what the package carries is saved, and comes back', function () {
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'tipo_paquete' => 'Productos frágiles',
            'peso_paquete' => 'Entre 10 y 20 kg',
            'valor_declarado' => '85000',
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->tipo_paquete)->toBe('Productos frágiles')
        ->and($pedido->peso_paquete)->toBe('Entre 10 y 20 kg')
        ->and($pedido->valor_declarado)->toBe('85000.00')
        // Y vuelven en la respuesta, que es cómo el consumidor confirma que llegaron.
        ->and($respuesta->json('pedido.tipo_paquete'))->toBe('Productos frágiles')
        ->and($respuesta->json('pedido.peso_paquete'))->toBe('Entre 10 y 20 kg')
        ->and($respuesta->json('pedido.valor_declarado'))->toBe('85000');
});

test('the three stay optional, like before', function () {
    // El alta más simple sigue siendo la de siempre: nada de esto es obligatorio.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->tipo_paquete)->toBeNull()
        ->and($pedido->peso_paquete)->toBeNull()
        ->and($pedido->valor_declarado)->toBeNull();
});

test('a package type or weight outside the list is refused, and says which ones there are', function (string $campo, string $valor) {
    /*
    | ⚠️ **Lista cerrada y no texto libre**, al revés que en el alta de la app. La app manda
    | lo que la persona eligió de dos grupos de radios; un consumidor externo escribe lo que
    | quiere, y un «paquetito» en la columna es un valor que el panel y el teléfono del cadete
    | no saben mostrar — y nadie se entera hasta que el cadete abre el pedido.
    */
    Http::fake();
    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta([$campo => $valor]))
        ->assertStatus(422);

    // El mensaje trae la lista: el `in` de Laravel sólo dice que el valor es inválido, y de
    // un endpoint externo se espera que diga cuáles se aceptan.
    expect($respuesta->json('error.'.$campo.'.0'))->toContain('Documentos')
        ->and(Pedido::query()->count())->toBe(0);
})->with([
    'un tipo inventado' => ['tipo_paquete', 'Paquetito'],
    'un tipo con otra capitalización' => ['tipo_paquete', 'documentos'],
]);

test('and so is a weight outside its own list', function () {
    Http::fake();
    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['peso_paquete' => 'Mas de 100 kg']))
        ->assertStatus(422);

    expect($respuesta->json('error.peso_paquete.0'))->toContain('Hasta 10 kg');
});

test('the four types and the two weights of the app all get in', function () {
    // ⚠️ Las listas se midieron contra los 971.357 pedidos de producción y coinciden con los
    // radios de la app. Esta prueba es la que avisa si alguna se desincroniza.
    $cuenta = unaCuentaDeApi();

    foreach (Paquete::TIPOS as $tipo) {
        foreach (Paquete::PESOS as $peso) {
            googleContesta();

            conCredencial($cuenta)
                ->postJson('/api/clientesapi/pedidos', elAlta([
                    'tipo_paquete' => $tipo,
                    'peso_paquete' => $peso,
                ]))
                ->assertOk();
        }
    }

    expect(Pedido::query()->count())->toBe(count(Paquete::TIPOS) * count(Paquete::PESOS));
});

test('the declared value has the same ceiling as the other money', function () {
    // Es `numeric(12,2)` como las otras dos columnas de plata. Ver API 2/7.
    Http::fake();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'valor_declarado' => bcadd(Monto::maximo(), '0.01', 2),
        ]))
        ->assertStatus(422);

    expect(Pedido::query()->count())->toBe(0);
});

// --------------------------------- lo que ya se resolvió no se tira (6/7)

/*
| La caída parcial de Google.
|
| ⚠️ **Medido el 2026-11-26 con las dos geocodificaciones OK y Directions en 500: el pedido
| entraba «Sin asignar», sin precio y CON 0 PARADAS, habiendo pagado tres llamadas.** El
| `catch` del alta reemplazaba la cotización entera por nulos, así que los dos extremos —que
| ya habían vuelto con sus coordenadas y su `place_id`— se descartaban.
|
| ⚠️ Lo que se perdía no es cosmético: esas paradas son lo que deja recotizar el pedido desde
| el panel sin volver a geocodificar, y lo que lo hace repetible.
*/

test('when only Directions falls, the order keeps its two stops', function () {
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion()),
        GoogleMaps::DIRECTIONS.'*' => Http::response('', 500),
    ]);

    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    $pedido = Pedido::query()->sole();

    // Entra sin precio, para que lo cotice una persona: eso no cambia.
    expect($respuesta->json('pedido.estado'))->toBe(Pedido::ESTADO_SIN_ASIGNAR)
        ->and($pedido->valor)->toBeNull()
        // Y con las dos paradas, que es lo que antes se tiraba.
        ->and($pedido->paradas()->count())->toBe(2);

    $paradas = $pedido->paradas()->orderBy('orden')->get();

    expect($paradas->pluck('localidad')->all())
        ->toBe(['San Miguel de Tucumán', 'San Miguel de Tucumán'])
        ->and($paradas->every(fn ($parada): bool => $parada->place_id !== null))->toBeTrue()
        ->and($paradas->every(fn ($parada): bool => $parada->lat !== null))->toBeTrue();
});

test('and with the whole of Google down it still gets in without stops', function () {
    // ⚠️ El caso que ya estaba fijado y que NO cambia: si se cae la primera geocodificación,
    // no hay nada resuelto y una parada sin dirección ni coordenadas no diría nada.
    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response('', 500)]);

    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    expect(Pedido::query()->sole()->paradas()->count())->toBe(0);
});

test('if the second geocoding falls, the first one is still kept', function () {
    /*
    | ⚠️ El caso del medio, que no es ninguno de los dos anteriores: el origen ya volvió
    | resuelto y el destino no. Se guarda la parada que existe. Por eso los dos extremos se
    | registran por separado y por eso el `orden` importa: una sola parada no puede
    | confundirse con «de acá salió».
    */
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::sequence()
            ->push(unaGeocodificacion())
            ->push(null, 500),
        GoogleMaps::DIRECTIONS.'*' => Http::response(unaRuta()),
    ]);

    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    $paradas = Pedido::query()->sole()->paradas()->get();

    expect($paradas)->toHaveCount(1)
        ->and($paradas->first()->orden)->toBe(ParadaPedido::ORDEN_DEL_ORIGEN);
});

test('with coordinates and Directions down, the address is the one Google returned', function () {
    // ⚠️ Es la otra cosa que se recupera: `direccionParaGuardar()` sólo puede usar la
    // dirección formateada si la ubicación sobrevivió a la caída. Antes caía al
    // «lat,lng» de respaldo, que es una dirección que nadie lee.
    Http::fake([
        GoogleMaps::GEOCODING.'*' => Http::response(unaGeocodificacion(
            direccion: 'Muñecas 500, San Miguel de Tucumán, Tucumán, Argentina',
        )),
        GoogleMaps::DIRECTIONS.'*' => Http::response('', 500),
    ]);

    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', [
            'origen' => 'Panadería La Esquina',
            'destino' => 'Ana Gómez',
            'destino_telefono' => '3815551234',
            'origen_lat' => '-26.8241',
            'origen_lng' => '-65.2226',
            'destino_lat' => '-26.8300',
            'destino_lng' => '-65.2100',
        ])
        ->assertOk();

    expect(Pedido::query()->sole()->direccion)
        ->toBe('Muñecas 500, San Miguel de Tucumán, Tucumán, Argentina');
});

// ------------------------------------------------ leer el estado del pedido (4/7)

/*
| La consulta.
|
| ⚠️ **Medido el 2026-11-26: `GET pedidos` daba 405 y `GET pedidos/{id}` daba 404.** El
| tercero daba de alta el pedido y no sabía nunca más nada: ni que se asignó, ni que se
| entregó, **ni cuánto salió** cuando entró sin precio porque el mapa estaba caído — y ese
| caso existe a propósito.
|
| Lo que estas pruebas fijan, además de que se pueda leer: que un pedido ajeno dé 404 y no
| 403, y que el `estado` que viaja sea el crudo del servidor.
*/

test('a third party reads its own order', function () {
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $alta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    $id = $alta->json('pedido.id');

    $consulta = conCredencial($cuenta)
        ->getJson('/api/clientesapi/pedidos/'.$id)
        ->assertOk();

    expect($consulta->json('ok'))->toBeTrue()
        ->and($consulta->json('pedido.id'))->toBe($id)
        ->and($consulta->json('pedido.numero'))->toBe($alta->json('pedido.numero'))
        ->and($consulta->json('pedido.estado'))->toBe(Pedido::ESTADO_ACEPTADO);
});

test('and sees the state and the cost as they are now, not as they were', function () {
    /*
    | ⚠️ **Es el motivo de la tarjeta, no un detalle.** Un pedido que entra cuando el mapa
    | está caído nace sin precio y en «Sin asignar» para que lo cotice una persona; sin
    | consulta, el tercero no tenía manera de enterarse de cuánto le salió. Acá se simula lo
    | que hace esa persona desde el panel y se comprueba que la consulta lo refleje.
    */
    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response('', 500)]);
    $cuenta = unaCuentaDeApi();

    $alta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk();

    expect($alta->json('pedido.estado'))->toBe(Pedido::ESTADO_SIN_ASIGNAR)
        ->and($alta->json('pedido.costo'))->toBeNull();

    // Lo que haría el mostrador: le pone precio y le asigna un cadete.
    $pedido = Pedido::query()->sole();
    $pedido->valor = '4500.00';
    $pedido->estado = Pedido::ESTADO_ASIGNADO;
    $pedido->save();

    $consulta = conCredencial($cuenta)
        ->getJson('/api/clientesapi/pedidos/'.$pedido->id)
        ->assertOk();

    expect($consulta->json('pedido.estado'))->toBe(Pedido::ESTADO_ASIGNADO)
        ->and($consulta->json('pedido.costo'))->toBe('4500');
});

test('the order of another account answers 404, not 403', function () {
    /*
    | ⚠️ **La diferencia no es cosmética.** Es un id correlativo en la URL: un 403 confirma
    | que ese pedido existe, y con eso se recorre la tabla contando los pedidos de los demás.
    | Es el mismo criterio de los tres endpoints de la app de clientes, y es de lo que se
    | aprendió en SEC-15.
    */
    googleContesta();
    $mia = unaCuentaDeApi();
    $ajena = User::factory()->create([
        'rol_id' => Rol::query()->where('rol', Rol::CLIENTE_API)->value('id'),
        'email' => 'la-de-al-lado@example.test',
    ]);

    $suyo = conCredencial($ajena)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk()
        ->json('pedido.id');

    $respuesta = conCredencial($mia)
        ->getJson('/api/clientesapi/pedidos/'.$suyo)
        ->assertNotFound();

    expect($respuesta->json('code'))->toBe(404)
        // Y el cuerpo no distingue «no es tuyo» de «no existe», que es la mitad del asunto.
        ->and($respuesta->json('error'))->toBe('No existe ese pedido.');
});

test('and one that does not exist answers the same thing', function () {
    Http::fake();
    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->getJson('/api/clientesapi/pedidos/999999')
        ->assertNotFound();

    expect($respuesta->json('error'))->toBe('No existe ese pedido.');
});

test('a pedido of the counter is not readable by the API either', function () {
    // Un pedido cargado desde el mostrador no tiene `user_id` de la integración, así que no
    // es «de esa cuenta» y no se lee. Es la misma consulta: nada especial para este caso.
    Http::fake();
    $cuenta = unaCuentaDeApi();
    $delMostrador = Pedido::factory()->create(['plataforma_origen' => Pedido::PLATAFORMA_WEB]);

    conCredencial($cuenta)
        ->getJson('/api/clientesapi/pedidos/'.$delMostrador->id)
        ->assertNotFound();
});

test('it can also be read by the reference the consumer gave it', function () {
    // ⚠️ Es la otra mitad de por qué la referencia de 3/7 es un campo y no una cabecera: una
    // cabecera sirve para desduplicar y nada más, un campo además se consulta. Así el tercero
    // no tiene que guardar nuestro id.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $alta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-5512']))
        ->assertOk();

    $consulta = conCredencial($cuenta)
        ->getJson('/api/clientesapi/pedidos/referencia/ORD-5512')
        ->assertOk();

    expect($consulta->json('pedido.id'))->toBe($alta->json('pedido.id'))
        ->and($consulta->json('pedido.referencia_externa'))->toBe('ORD-5512');
});

test('a numeric reference is not confused with our id', function () {
    /*
    | ⚠️ **Es el motivo de que la referencia tenga su propia ruta.** Un tercero que numera sus
    | pedidos de a uno manda `1`: si la referencia compartiera `pedidos/{pedido}`, `pedidos/1`
    | sería ambiguo entre su primer pedido y el pedido 1 de la base, que es de otro.
    */
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $alta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => '1']))
        ->assertOk();

    $id = $alta->json('pedido.id');

    // Por la referencia «1» se llega a SU pedido, cualquiera sea nuestro id.
    expect(conCredencial($cuenta)->getJson('/api/clientesapi/pedidos/referencia/1')->json('pedido.id'))
        ->toBe($id);

    // Y `pedidos/1` sigue siendo el id 1, que no es el suyo salvo casualidad.
    $porId = conCredencial($cuenta)->getJson('/api/clientesapi/pedidos/1');

    expect($porId->status())->toBe($id === 1 ? 200 : 404);
});

test('the reference of another account is not found either', function () {
    googleContesta();
    $mia = unaCuentaDeApi();
    $ajena = User::factory()->create([
        'rol_id' => Rol::query()->where('rol', Rol::CLIENTE_API)->value('id'),
        'email' => 'la-de-enfrente@example.test',
    ]);

    conCredencial($ajena)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'SUYA-1']))
        ->assertOk();

    conCredencial($mia)
        ->getJson('/api/clientesapi/pedidos/referencia/SUYA-1')
        ->assertNotFound();
});

test('reading needs its own permission', function () {
    // Una credencial emitida para cotizar y crear no lee: es para lo que `pedidos:leer`
    // existía desde 1/7, cuando todavía no tenía endpoint.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $id = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertOk()
        ->json('pedido.id');

    conCredencial($cuenta, [CredencialDeIntegracion::COTIZAR, CredencialDeIntegracion::CREAR])
        ->getJson('/api/clientesapi/pedidos/'.$id)
        ->assertForbidden();

    conCredencial($cuenta, [CredencialDeIntegracion::LEER])
        ->getJson('/api/clientesapi/pedidos/'.$id)
        ->assertOk();
});

// --------------------------------------------- que un reintento no duplique (3/7)

/*
| La idempotencia del alta.
|
| ⚠️ **Medido el 2026-11-26: dos altas idénticas seguidas creaban dos pedidos.** Y no es
| teórico: el alta hace hasta tres llamadas a Google, cada una con hasta cinco segundos de
| espera, así que puede tardar unos quince en contestar. Un cliente HTTP con un timeout de
| diez corta y reintenta, y el reintento creaba otro pedido: **un cadete saliendo dos veces
| al mismo lugar y dos viajes cobrados al tercero.**
|
| Lo resuelve una referencia que el consumidor manda, un índice único parcial por cuenta, y
| un reenvío que contesta 200 con el pedido original. Ver la migración
| `add_referencia_externa_to_pedidos` y `PedidoController::store()`.
*/

test('two identical creates with the same reference leave one order', function () {
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $primera = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-7781']))
        ->assertOk();

    $segunda = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-7781']))
        ->assertOk();

    expect(Pedido::query()->count())->toBe(1)
        // La segunda devuelve el MISMO pedido, con el mismo número.
        ->and($segunda->json('pedido.numero'))->toBe($primera->json('pedido.numero'))
        ->and($segunda->json('pedido.id'))->toBe($primera->json('pedido.id'))
        ->and($segunda->json('pedido.referencia_externa'))->toBe('ORD-7781')
        ->and($segunda->json('ok'))->toBeTrue();
});

test('and the resend does not pay for Google again', function () {
    // ⚠️ La otra mitad de buscar antes de cotizar: tres llamadas por cada reintento es
    // dinero, y el reintento es justamente lo que pasa cuando la red está mala.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-1']))
        ->assertOk();

    $llamadasDelPrimero = count(Http::recorded());

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-1']))
        ->assertOk();

    expect(count(Http::recorded()))->toBe($llamadasDelPrimero);
});

test('the index is what stops two orders with the same reference', function () {
    // ⚠️ Escrito directo contra la tabla, sin pasar por la API: lo que se fija es que la
    // garantía esté en la BASE y no en una consulta previa del código. Es el mismo
    // razonamiento del índice que evita cobrar dos veces el mismo pedido (COB-1).
    $cuenta = unaCuentaDeApi();

    $unPedido = fn (): Pedido => Pedido::query()->create([
        'user_id' => $cuenta->id,
        'referencia_externa' => 'ORD-UNICO',
        'estado' => Pedido::ESTADO_SIN_ASIGNAR,
        'plataforma_origen' => Pedido::PLATAFORMA_API,
        'direccion' => 'San Luis 312',
        'destino' => 'Muñecas 500',
    ]);

    $unPedido();

    // ⚠️ El `INSERT` que falla va dentro de una transacción, que abre un savepoint: sin eso
    // PostgreSQL aborta la transacción de la prueba entera y la consulta de abajo falla por
    // el motivo equivocado. Es lo mismo que hace `SchemaConstraintsTest`.
    expect(fn () => DB::transaction($unPedido))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(Pedido::query()->where('referencia_externa', 'ORD-UNICO')->count())->toBe(1);
});

test('two creates at the same time leave one order, and the loser gets it too', function () {
    /*
    | ⚠️ **Es el caso que la consulta previa no puede atrapar, y es el que de verdad pasa.**
    | Cuando a un cliente se le vence el timeout, su primera petición sigue viva del lado del
    | servidor —esperando a Google hasta quince segundos—, así que las dos buscan antes de que
    | cualquiera haya insertado y las dos deciden crear.
    |
    | ⚠️ **El entrelazado se fuerza desde la respuesta de Google, y el lugar importa.** El
    | pedido «de la otra petición» se inserta justo cuando esta está esperando el mapa: ya
    | pasó su consulta previa y todavía no abrió su transacción. Hacerlo desde un evento del
    | modelo no serviría —quedaría DENTRO de la transacción que después se deshace, así que el
    | competidor desaparecería con ella y no habría nada que devolver—, y es la clase de
    | prueba que pasa en verde comprobando lo contrario de lo que dice.
    |
    | Lo que se comprueba es que el choque contra `pedidos_referencia_externa_por_cuenta` NO
    | sea un 500 sino el pedido que ganó.
    */
    $cuenta = unaCuentaDeApi();
    $laOtra = null;

    $laOtraPeticion = function () use ($cuenta, &$laOtra): void {
        $laOtra ??= Pedido::query()->create([
            'user_id' => $cuenta->id,
            'referencia_externa' => 'ORD-SIMULTANEO',
            'estado' => Pedido::ESTADO_SIN_ASIGNAR,
            'plataforma_origen' => Pedido::PLATAFORMA_API,
            'direccion' => 'San Luis 312',
            'destino' => 'Muñecas 500',
        ]);
    };

    Http::fake([
        GoogleMaps::GEOCODING.'*' => function () use ($laOtraPeticion): PromiseInterface {
            $laOtraPeticion();

            return Http::response(unaGeocodificacion());
        },
        GoogleMaps::DIRECTIONS.'*' => Http::response(unaRuta()),
    ]);

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-SIMULTANEO']))
        ->assertOk();

    expect(Pedido::query()->where('referencia_externa', 'ORD-SIMULTANEO')->count())->toBe(1)
        ->and($respuesta->json('pedido.id'))->toBe($laOtra->id)
        ->and($respuesta->json('ok'))->toBeTrue();
});

test('a create without a reference still works, as many times as it is sent', function () {
    // ⚠️ El campo es opcional: la integración más simple es un POST y nada más, y eso tiene
    // que seguir funcionando igual que antes. Sin referencia no hay nada que desduplicar, así
    // que dos altas iguales son dos pedidos — que es lo correcto, porque pueden ser dos.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();
    conCredencial($cuenta)->postJson('/api/clientesapi/pedidos', elAlta())->assertOk();

    expect(Pedido::query()->count())->toBe(2)
        ->and(Pedido::query()->whereNotNull('referencia_externa')->count())->toBe(0);
});

test('the same reference in two accounts is two orders', function () {
    // ⚠️ Por cuenta y no global: dos terceros pueden llamar «1» a su primer pedido sin
    // pisarse. Es el mismo criterio con el que el cursor de la app resuelve sólo entre los
    // pedidos de ese cliente.
    googleContesta();
    $una = unaCuentaDeApi();
    $otra = User::factory()->create([
        'rol_id' => Rol::query()->where('rol', Rol::CLIENTE_API)->value('id'),
        'email' => 'la-otra-integracion@example.test',
    ]);

    conCredencial($una)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => '1']))
        ->assertOk();
    conCredencial($otra)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => '1']))
        ->assertOk();

    expect(Pedido::query()->count())->toBe(2)
        ->and(Pedido::query()->pluck('user_id')->sort()->values()->all())
        ->toBe(collect([$una->id, $otra->id])->sort()->values()->all());
});

test('a reference sent as a number is accepted, and is the same one as text', function () {
    // ⚠️ Un tercero que numera sus pedidos de a uno manda `1` sin comillas, que es un entero
    // en JSON: la regla `string` sola lo rechazaría. Y el reintento puede mandarlo como texto.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $primera = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 7781]))
        ->assertOk();

    $segunda = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => '7781']))
        ->assertOk();

    expect(Pedido::query()->count())->toBe(1)
        ->and($segunda->json('pedido.id'))->toBe($primera->json('pedido.id'))
        ->and(Pedido::query()->sole()->referencia_externa)->toBe('7781');
});

test('and a space of difference is the same reference, not another order', function () {
    // ⚠️ Es correctitud y no prolijidad: si `" A-1"` no se reconociera como `"A-1"`, el
    // reintento que trae un espacio de más duplica — el caso exacto que esto evita.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'A-1']))
        ->assertOk();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => '  A-1 ']))
        ->assertOk();

    expect(Pedido::query()->count())->toBe(1)
        ->and(Pedido::query()->sole()->referencia_externa)->toBe('A-1');
});

test('a blank reference counts as no reference at all', function (string $referencia) {
    /*
    | ⚠️ **No lo decide esta API sino el middleware global, y conviene tenerlo fijado porque
    | cambia lo que hay que documentar.** `TrimStrings` convierte `"   "` en `""` y
    | `ConvertEmptyStringsToNull` lo convierte en null antes de que la validación vea nada, así
    | que el alta la trata como ausente: crea el pedido y contesta 200. Un consumidor que mande
    | la referencia en blanco **no queda protegido contra duplicados y no se entera por la
    | respuesta** — es justo lo que tiene que decir la documentación de 7/7.
    |
    | Se intentó exceptuar el campo del recorte para poder contestar 422, y se descartó: esa
    | lista vive en estado estático que el framework vacía entre pruebas, así que la garantía
    | no se podía fijar. Mejor un comportamiento documentado que uno que no se puede probar.
    */
    googleContesta();
    $cuenta = unaCuentaDeApi();

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => $referencia]))
        ->assertOk();

    expect(Pedido::query()->sole()->referencia_externa)->toBeNull();
})->with([
    'sólo espacios' => ['   '],
    'una tabulación' => ["\t"],
]);

test('and one longer than the column is refused', function () {
    Http::fake();
    $cuenta = unaCuentaDeApi();

    $respuesta = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'referencia_externa' => str_repeat('X', Pedido::LARGO_DE_REFERENCIA_EXTERNA + 1),
        ]))
        ->assertStatus(422);

    expect($respuesta->json('error.referencia_externa.0'))
        ->toContain((string) Pedido::LARGO_DE_REFERENCIA_EXTERNA);
});

test('the one right at the column length is accepted', function () {
    // El borde justo tiene que entrar: un tope de menos rechaza referencias que la columna
    // aceptaba, y el consumidor no tiene manera de saber que le cortaron la suya.
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $justa = str_repeat('X', Pedido::LARGO_DE_REFERENCIA_EXTERNA);

    conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => $justa]))
        ->assertOk();

    expect(Pedido::query()->sole()->referencia_externa)->toBe($justa);
});

test('the column is as long as the model says it is', function () {
    // ⚠️ La validación lee el largo de `Pedido::LARGO_DE_REFERENCIA_EXTERNA`; esto comprueba
    // que esa constante siga siendo la columna. Es lo mismo que hace `MontoTest` con los
    // topes de dinero.
    $forma = DB::selectOne(
        'select character_maximum_length as largo
         from information_schema.columns
         where table_schema = current_schema() and table_name = ? and column_name = ?',
        ['pedidos', 'referencia_externa'],
    );

    expect($forma)->not->toBeNull()
        ->and((int) $forma->largo)->toBe(Pedido::LARGO_DE_REFERENCIA_EXTERNA);
});

test('a cancelled order frees its reference', function () {
    /*
    | ⚠️ **Es una consecuencia del índice parcial, y es la que se quiere.** Los cancelados y
    | los rechazados viven sólo como borrado lógico, así que incluirlos en el índice dejaría a
    | un tercero sin poder volver a usar la referencia de un pedido que se canceló — y peor,
    | la búsqueda del alta no ve los borrados, así que chocaría con el índice y no encontraría
    | nada que devolver: un 500. El reintento que importa llega a los segundos, no después de
    | una cancelación.
    */
    googleContesta();
    $cuenta = unaCuentaDeApi();

    $primera = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-9']))
        ->assertOk();

    Pedido::query()->sole()->delete();

    $segunda = conCredencial($cuenta)
        ->postJson('/api/clientesapi/pedidos', elAlta(['referencia_externa' => 'ORD-9']))
        ->assertOk();

    expect($segunda->json('pedido.id'))->not->toBe($primera->json('pedido.id'))
        ->and(Pedido::query()->count())->toBe(1)
        ->and(Pedido::withTrashed()->count())->toBe(2);
});

// ------------------------------------------------------------ hasta cuánta plata

/*
| El techo de `envia_dinero_monto`.
|
| ⚠️ **Medido el 2026-11-26 ejecutando los endpoints**: con `envia_dinero_monto:
| 99999999999999` el alta contestaba **500** —`SQLSTATE[22003]: numeric field overflow`, y
| con `APP_DEBUG` prendido el cuerpo traía el host, la base y el SQL del insert— y la
| cotización contestaba **200 con un costo de catorce dígitos**. La misma entrada, dos
| respuestas y ninguna correcta. Ver `App\Support\Monto` y `Cotizador::garantiaMaxima()`.
*/

test('un monto que no entra en la columna es 422 y no 500', function () {
    Http::fake();

    $pasado = bcadd(Cotizador::garantiaMaxima(), '0.01', 2);

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta(['envia_dinero_monto' => $pasado]))
        ->assertStatus(422);

    expect($respuesta->json('code'))->toBe(422)
        // El mensaje dice el máximo: sin la cifra, el que integra prueba a ver dónde está.
        ->and($respuesta->json('error.envia_dinero_monto.0'))
        ->toContain(Monto::comoTexto(Cotizador::garantiaMaxima()))
        ->and(Pedido::query()->count())->toBe(0);

    // Y no se gastó una llamada a Google en algo que ya se sabía que no iba a entrar.
    Http::assertNothingSent();
});

test('y en la cotización también, que antes contestaba un precio de catorce dígitos', function () {
    Http::fake();

    $pasado = bcadd(Cotizador::garantiaMaxima(), '0.01', 2);

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje(['envia_dinero_monto' => $pasado]))
        ->assertStatus(422);

    expect($respuesta->json('error.envia_dinero_monto.0'))->toBeString();

    Http::assertNothingSent();
});

test('el techo es el último que entra, y un pedido con el techo justo se guarda', function () {
    /*
    | ⚠️ Es la mitad que una prueba de «rechaza lo grande» no cubre: un tope de más deja
    | volver el 500, y un tope de menos rechaza plata que la columna aceptaba sin que nadie
    | se dé cuenta. Acá el valor del borde entra, se guarda y el precio también entra.
    */
    googleContesta();

    $respuesta = conCredencial()
        ->postJson('/api/clientesapi/pedidos', elAlta([
            'envia_dinero_monto' => Cotizador::garantiaMaxima(),
        ]))
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue();

    $pedido = Pedido::query()->sole();

    expect($pedido->garantia)->toBe(Cotizador::garantiaMaxima())
        ->and(bccomp(Pedido::comoMonto($pedido->valor), Monto::maximo(), 2))
        ->toBeLessThanOrEqual(0);
});

// ------------------------------------------------------------------- la puerta

test('the integration needs its own role', function () {
    Http::fake();

    $this->postJson('/api/clientesapi/pedidos/cotizar', elViaje())->assertUnauthorized();
    $this->postJson('/api/clientesapi/pedidos', elAlta())->assertUnauthorized();

    // ⚠️ El mismo guard lo usan las dos apps, que se registran solas. Sin el rol, el token de
    // un cliente entraba acá. Ver SEC-13.
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);
    $cliente = User::factory()->create(['rol_id' => $rol->id]);

    $this->actingAs($cliente, 'sanctum')
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertForbidden();
    $this->actingAs($cliente, 'sanctum')
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertForbidden();
});

// ---------------------------------------------------- cómo se dicen los errores de la puerta

/*
| ⚠️ Lo que fija esta sección es que los DOS errores que un tercero recibe primero hablen el
| mismo formato que el resto de la API. Los armaba Laravel —`{"message":"Unauthenticated."}`,
| `{"message":"Invalid ability provided."}`, en inglés y con el stack entero encima cuando
| `APP_DEBUG` está prendido—, así que un cliente que lea `code` no lo encontraba justo en el
| error de credencial. Ver `ErroresDeLaApiDeIntegracion`.
*/

test('a request without a credential is refused in the API format', function () {
    Http::fake();

    $respuesta = $this->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertUnauthorized();

    expect($respuesta->json('code'))->toBe(401)
        ->and($respuesta->json('error'))->toBeString()->toContain('Authorization')
        // Nada de lo que Laravel pone de su lado: ni `message`, ni el stack.
        ->and($respuesta->json('message'))->toBeNull()
        ->and($respuesta->json('trace'))->toBeNull()
        ->and($respuesta->json('file'))->toBeNull();
});

test('and so is one with a token that does not exist', function () {
    Http::fake();

    $respuesta = test()->withToken('1|nodeberiaservir')
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertUnauthorized();

    expect($respuesta->json('code'))->toBe(401)
        ->and($respuesta->json('error'))->toBeString();
});

test('a credential missing the permission is told which one it needs', function () {
    // ⚠️ Es lo accionable del 403: el que integra no eligió los permisos de su credencial
    // —los eligió la cadetería al emitirla—, así que sin el nombre del permiso no tiene
    // manera de saber qué pedir.
    googleContesta();

    $respuesta = conCredencial(permisos: [CredencialDeIntegracion::COTIZAR])
        ->postJson('/api/clientesapi/pedidos', elAlta())
        ->assertForbidden();

    expect($respuesta->json('code'))->toBe(403)
        ->and($respuesta->json('error'))
        ->toContain(CredencialDeIntegracion::CREAR)
        ->toContain(CredencialDeIntegracion::PERMISOS[CredencialDeIntegracion::CREAR])
        ->and($respuesta->json('message'))->toBeNull()
        ->and($respuesta->json('trace'))->toBeNull();
});

test('and an account that is not an integration gets the same format', function () {
    Http::fake();

    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);
    $cliente = User::factory()->create(['rol_id' => $rol->id]);

    $respuesta = $this->actingAs($cliente, 'sanctum')
        ->postJson('/api/clientesapi/pedidos/cotizar', elViaje())
        ->assertForbidden();

    expect($respuesta->json('code'))->toBe(403)
        ->and($respuesta->json('error'))->toBeString()->not->toBeEmpty()
        ->and($respuesta->json('message'))->toBeNull();
});

test('the apps keep receiving the error Laravel always gave them', function () {
    /*
    | ⚠️ **Esto no es una omisión, es la decisión.** Hay teléfonos con versiones viejas de
    | las dos apps allá afuera, y cambiarles la forma del 401 desde el servidor sería romper
    | algo que funciona para arreglar algo que todavía nadie usa. El renderizador nuevo mira
    | el prefijo `api/clientesapi/*` y devuelve null para todo lo demás; esta prueba es la
    | que avisa si alguna vez deja de hacerlo.
    */
    $respuesta = $this->getJson('/api/clientesapp/getpedidos')->assertUnauthorized();

    expect($respuesta->json('message'))->toBe('Unauthenticated.')
        ->and($respuesta->json('code'))->toBeNull();
});
