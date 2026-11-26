<?php

use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\DireccionCliente;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\GoogleMaps;
use App\Support\Ubicacion;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpException;

/*
| La app que HOY está en los teléfonos tiene que seguir funcionando.
|
| No hay forzado de actualización: el día que exista, va a ser nuevo. Hasta entonces, cada
| cosa que se agregue del lado del servidor tiene que entrar sin romper lo que ya está
| publicado, y «entrar sin romper» no es algo que se pueda revisar leyendo: alcanza con que
| alguien marque un campo nuevo como `required` para que todos los pedidos de la app empiecen
| a dar 422.
|
| Este archivo es el candado. Cada cuerpo de petición de acá es una **transcripción literal**
| de lo que arma la app, con el archivo y la línea anotados, tomada del commit `5198fde` de
| `mensajes-cadeteria-app`. No se arman con los helpers de los otros tests a propósito: si un
| helper se actualiza junto con un cambio del servidor, deja de representar al teléfono. Acá
| se copia a mano y se revisa contra el repo de la app cuando ésta se publica.
|
| ⚠️ **Si una prueba de este archivo falla, la respuesta por omisión no es arreglar la
| prueba**: es que el cambio del servidor necesita o una versión nueva de la app en Play, o
| hacerse de otra forma. Cambiar estos cuerpos sólo vale cuando se publicó una app nueva que
| manda otra cosa, y entonces hay que decir en el commit qué versión.
|
| Los 16 endpoints que la app llama están en `data.service.ts` y `authentication.service.ts`.
*/

function unClienteDeLaAppPublicada(): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'publicada@example.test',
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create([
        'user_id' => $cuenta->id,
        'nombres' => 'Juan',
        'apellidos' => 'Pérez',
        'direccion' => 'Balcarce 100',
        'telefono' => '3815551234',
        'plataforma' => Cliente::PLATAFORMA_APP,
    ]);
}

function laTarifaParaLaAppPublicada(): void
{
    foreach ([
        'COSTO_MINIMO' => '3000',
        'COSTO_POR_KM' => '500',
        'COSTO_TARIFA_LARGA' => '600',
        'COSTO_RETORNO' => '1000',
        'COSTO_GARANTIA' => '200',
        'TIEMPO_DE_DEMORA' => '30 a 45 minutos',
    ] as $nombre => $valor) {
        Configuracion::query()->updateOrCreate(['nombre' => $nombre], [
            'titulo' => $nombre,
            'tipo' => $nombre === 'TIEMPO_DE_DEMORA' ? Configuracion::TIPO_TEXTO : Configuracion::TIPO_NUMERO,
            'valor' => $valor,
        ]);
    }
}

// --------------------------------------------------------- las URL que la app pide

test('every url the published app calls still answers', function () {
    /*
    | Lo que esto cuida es que nadie renombre ni mueva una ruta que la app tiene escrita
    | adentro.
    |
    | ⚠️ **Se le pregunta al enrutador en vez de hacer la petición**, y la diferencia importa:
    | pegarle a `verificar/1` da 404 aunque la ruta exista, porque el binding no encuentra la
    | cuenta 1. O sea que un 404 no distingue «esta ruta no existe» de «ese id no existe», y
    | una prueba que no los distinga no sirve para lo que está acá: se pondría verde el día que
    | alguien borre la ruta.
    |
    | Las dos de la contraseña son del archivo del cadete y las comparten las dos apps: la de
    | clientes las llama desde `authentication.service.ts`.
    */
    $urls = [
        // data.service.ts
        ['GET', '/api/clientesapp/getinicio'],
        ['GET', '/api/clientesapp/getperfil'],
        ['POST', '/api/clientesapp/editarperfil'],
        ['GET', '/api/clientesapp/getpedidos'],
        ['GET', '/api/clientesapp/pedidos/1'],
        ['POST', '/api/clientesapp/pedidos/1/aceptar'],
        ['DELETE', '/api/clientesapp/pedidos/1'],
        // ⚠️ Con la barra final, que es como la manda `data.service.ts:76`.
        ['POST', '/api/v2/clientesapp/pedidos/'],
        ['GET', '/api/v2/clientesapp/pedidos/cotizar'],
        // authentication.service.ts
        ['POST', '/api/clientesapp/login'],
        ['POST', '/api/clientesapp/logout'],
        ['POST', '/api/clientesapp/register'],
        ['POST', '/api/clientesapp/verificar/1'],
        ['GET', '/api/clientesapp/verificar/1/reenviar'],
        ['POST', '/api/clientesapp/guardarfcmtoken'],
        ['GET', '/api/clientesapp/registerCliente/getCliente'],
        ['POST', '/api/clientesapp/registerCliente/1'],
        ['POST', '/api/password/sendcode'],
        ['POST', '/api/password/reset'],
    ];

    $rutas = Route::getRoutes();

    foreach ($urls as [$metodo, $url]) {
        // `match()` lanza NotFoundHttpException cuando ninguna ruta toma esa URL, y
        // MethodNotAllowedHttpException cuando existe con otro verbo. No corre middleware ni
        // binding, así que lo único que puede hacerla fallar es que la ruta no esté.
        expect(fn () => $rutas->match(Request::create($url, $metodo)))
            ->not->toThrow(HttpException::class, $metodo.' '.$url);
    }
});

// ------------------------------------------------------------------ cargar un pedido

test('the published app can still load an order, with the body it actually sends', function () {
    laTarifaParaLaAppPublicada();

    $cliente = unClienteDeLaAppPublicada();

    /*
    | Transcripción de `modal-confirmar.component.ts:95-110`. Son CATORCE claves y ninguna
    | más: ni `place_id`, ni coordenadas, ni nada de lo que se agregó en Direcciones 3/8.
    |
    | ⚠️ Esta prueba es la que falla si alguien vuelve obligatorio uno de los campos nuevos.
    | Ahí el pedido de cada cliente con la app publicada pasaría a dar 422, y lo único que se
    | vería del lado de la persona es el «Hubo un error.» del modal.
    */
    $elPedidoDeLaApp = [
        'direccion_origen_calle_altura' => 'San Luis 312',
        'direccion_origen_depto' => null,
        'direccion_origen_localidad' => 'San Miguel de Tucumán',
        'direccion_destino_calle_altura' => 'Muñecas 500',
        'direccion_destino_depto' => '3B',
        'direccion_destino_localidad' => 'Yerba Buena',
        'tipo_paquete' => 'Caja',
        'peso_paquete' => 'Hasta 5 kg',
        'retorno_origen' => false,
        'envia_dinero_monto' => null,
        'valor_declarado' => null,
        'telefono' => '3815551234',
        'detalle' => 'Timbre 3',
        'costo' => 4500,
    ];

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos/', $elPedidoDeLaApp)
        ->assertOk()
        ->assertJsonPath('ok', true);

    $pedido = Pedido::query()->sole();

    // El pedido queda igual de bien que antes de 3/8: con su texto, su precio y su estado.
    expect($pedido->direccion)->toBe('San Luis 312, San Miguel de Tucumán')
        ->and($pedido->destino)->toBe('Muñecas 500 3B, Yerba Buena')
        ->and($pedido->valor)->toBe('4500.00')
        ->and($pedido->estado)->toBe(Pedido::ESTADO_ACEPTADO)
        // Y sin punto, que es lo que corresponde: la app no lo manda. Las paradas se escriben
        // igual, con la calle y la localidad que sí manda desde siempre.
        ->and($pedido->origen()->tienePunto())->toBeFalse()
        ->and($pedido->origen()->place_id)->toBeNull()
        ->and($pedido->destino()->place_id)->toBeNull();
});

test('the published app can still ask for a price', function () {
    laTarifaParaLaAppPublicada();

    $cliente = unClienteDeLaAppPublicada();

    // Transcripción de `data.service.ts:105`: la distancia en METROS, calculada por el propio
    // teléfono con Google Maps. El servidor no geocodifica nada en este camino.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?'.http_build_query([
            'distancia' => 3_000,
            'retorno_origen' => 0,
            'envia_dinero_monto' => 0,
        ]))
        ->assertOk()
        ->assertJsonPath('ok', true)
        // La ÚNICA interfaz que declara esta app, `RespCotizarPedido`: `costo: number` y
        // `tiempo_de_demora`.
        ->assertJsonStructure(['costo', 'tiempo_de_demora']);
});

// ------------------------------------------------------------------------- el perfil

test('the published app can still read and write the free text address of the profile', function () {
    $cliente = unClienteDeLaAppPublicada();

    // `editar.page.ts:72-78` llena su formulario con esto, y `cliente.direccion` es un
    // `ion-input` de texto libre de 40 caracteres.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getperfil')
        ->assertOk()
        ->assertJsonPath('cliente.direccion', 'Balcarce 100')
        ->assertJsonStructure(['cliente' => ['_id', 'nombres', 'apellidos', 'direccion', 'telefono', 'user' => ['email']]]);

    /*
    | Y lo devuelve tal cual, que es `editar.page.ts:60-66`: cinco campos, los cinco
    | obligatorios para la app.
    |
    | ⚠️ **Esto es lo que 8/8 quiere cambiar**, y por eso está escrito acá. Esa tarjeta saca el
    | campo de texto libre de la pantalla de editar y lo reemplaza por el buscador. Cuando se
    | haga, el servidor **no puede** dejar de aceptar este cuerpo hasta que la app nueva esté
    | publicada y haya forzado de actualización: mientras conviva una app vieja, sigue
    | mandando `direccion` como texto.
    */
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/clientesapp/editarperfil', [
            'nombres' => 'Juan Carlos',
            'apellidos' => 'Pérez',
            'direccion' => 'Muñecas 1500',
            'telefono' => '3815559999',
            'email' => 'publicada@example.test',
        ])
        ->assertOk()
        ->assertJsonPath('cliente.direccion', 'Muñecas 1500');

    expect($cliente->refresh()->direccion)->toBe('Muñecas 1500');
});

// ---------------------------------------------------------------------- el registro

test('the published app can still register someone, address as free text', function () {
    Mail::fake();

    Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    // Transcripción de `register.page.ts:56-64` más el `fcm_token: null` que agrega al mandar.
    // La `direccion` de acá es el texto que 1/8 decidió NO convertir en una dirección
    // guardada: sigue entrando, sin localidad y sin coordenadas, porque es lo que la app pide.
    $this->postJson('/api/clientesapp/register', [
        'nombres' => 'Ana',
        'apellidos' => 'Gómez',
        'email' => 'ana@example.test',
        'direccion' => 'a la vuelta del hospital',
        'telefono' => '3815550000',
        'password' => 'LaClave.1',
        'password_confirmation' => 'LaClave.1',
        'fcm_token' => null,
    ])->assertOk();

    $cliente = Cliente::query()->where('telefono', '3815550000')->sole();

    expect($cliente->direccion)->toBe('a la vuelta del hospital')
        // ⚠️ Y no le quedó ninguna dirección guardada: la tabla de 1/8 sólo acepta direcciones
        // verificadas, y este texto no lo es. La app se la va a ofrecer como sugerencia (8/8).
        ->and($cliente->direcciones()->count())->toBe(0);
});

// ----------------------------------------------------------------- lo que la app lee

test('the list and the detail still carry the keys the screens read', function () {
    $cliente = unClienteDeLaAppPublicada();

    $pedido = Pedido::factory()->conElRecorrido()->create([
        'cliente_id' => $cliente->id,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
        'nombre_cliente' => null,
        'estado' => Pedido::ESTADO_COTIZADO,
    ]);

    // ⚠️ `_id` y no `id`: era el de MongoDB y así lo leen las pantallas. Un pedido con su
    // recorrido escrito tiene que verse igual que uno sin paradas, porque el recurso de la app
    // no cambió en 3/8: exponerlas es 4/8.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk()
        ->assertJsonPath('pedidos.0._id', (string) $pedido->id)
        ->assertJsonStructure(['pedidos' => [['_id', 'numero', 'direccion', 'destino', 'estado', 'valor']]]);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->assertJsonPath('pedido._id', (string) $pedido->id);
});

test('the published app still gets its whole history, with no parameters', function () {
    $cliente = unClienteDeLaAppPublicada();

    /*
    | `listado.page.ts` pide `/api/clientesapp/getpedidos` SIN parámetros y hace
    | `this.pedidos.set(res['pedidos'])`. La paginación se agregó como dos parámetros
    | opcionales justamente para que esta petición siga contestando lo mismo.
    |
    | ⚠️ **Hay un tope de seguridad y es un cambio real para esta app**: por encima de
    | `TOPE_DEL_LISTADO` deja de recibir el historial completo. Está tomado a conciencia —el
    | cliente con más pedidos tenía 19.387 y 5.121 KB de respuesta— y es el único punto en
    | que esta app ve algo distinto. Debajo del tope, que es donde está el 99% de los
    | clientes, no cambia nada.
    */
    foreach (range(1, 3) as $i) {
        Pedido::factory()->create([
            'cliente_id' => $cliente->id,
            'nombre_cliente' => null,
            'plataforma_origen' => Pedido::PLATAFORMA_APP,
            'estado' => Pedido::ESTADO_FINALIZADO,
        ]);
    }

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk()
        ->assertJsonPath('ok', true);

    expect($respuesta->json('pedidos'))->toHaveCount(3);

    // Y las claves que esa pantalla imprime siguen estando en cada pedido.
    expect($respuesta->json('pedidos.0'))
        ->toHaveKeys(['_id', 'numero', 'created_at', 'estado', 'valor']);
});

test('the home screen still only needs its carousel', function () {
    $cliente = unClienteDeLaAppPublicada();

    // `inicio.page.ts` hace una sola cosa: `this.slides = res['publicidades']`.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getinicio')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonStructure(['publicidades']);
});

test('the new saved addresses endpoints are invisible to the published app', function () {
    $cliente = unClienteDeLaAppPublicada();

    /*
    | Lo que 2/8 agregó es todo nuevo: ningún endpoint que la app conozca cambió de forma, y
    | estos cinco no los llama nadie todavía. Un cliente con direcciones guardadas tiene que
    | ver exactamente lo mismo que uno sin ellas en las pantallas que ya existen.
    */
    // ⚠️ Se guarda por el endpoint de verdad y no con la factory, porque la sincronía de
    // `clientes.direccion` la hace la API que escribe —`DireccionesDelCliente`— y no el
    // modelo: una fila creada por otro camino no la toca. Eso es lo que hay que probar.
    config()->set('services.google.maps_servidor', 'la-clave-de-prueba');

    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response([
        'status' => 'OK',
        'results' => [[
            'formatted_address' => 'San Luis 312, San Miguel de Tucumán, Tucumán',
            'place_id' => 'ChIJ-el-del-local',
            'geometry' => ['location' => ['lat' => -26.8255, 'lng' => -65.2237]],
            'address_components' => [
                ['long_name' => 'San Miguel de Tucumán', 'types' => ['locality']],
                ['long_name' => 'Tucumán', 'types' => ['administrative_area_level_1']],
            ],
        ]],
    ])]);

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', [
            'place_id' => 'ChIJ-el-del-local',
            'calle_altura' => 'San Luis 312',
            'depto' => null,
            'etiqueta' => 'Local',
        ])
        ->assertCreated();

    expect(DireccionCliente::query()->count())->toBe(1);

    // La principal sincronizó `clientes.direccion`, que es justamente lo que el panel y la app
    // ya leían: el dato mejoró de calidad sin cambiar de forma ni de lugar.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getperfil')
        ->assertOk()
        ->assertJsonPath('cliente.direccion', 'San Luis 312, San Miguel de Tucumán')
        // Y no apareció nada nuevo colgado del cliente que la app no sepa leer.
        ->assertJsonMissingPath('cliente.direcciones')
        ->assertJsonMissingPath('cliente.direccion_principal');
});

test('the published app keeps its own hardcoded coverage, and the server does not move it', function () {
    $cliente = unClienteDeLaAppPublicada();

    /*
    | 5/8 expone el área de cobertura para que la app deje de tenerla escrita adentro. Mientras
    | la app publicada siga en los teléfonos, **sigue usando su copia** —`LOCALIDADES_CUBIERTAS`
    | en `alta.page.ts:39` y la provincia contra el literal `'Tucumán'` en la 324—, así que lo
    | único que hay que fijar es que el endpoint nuevo no cambie nada de lo que ella ya pide.
    |
    | ⚠️ **Y que las dos copias digan lo mismo.** Es el riesgo concreto de esta tarjeta: el día
    | que se agregue una localidad en el servidor para la app nueva, la publicada la va a
    | rechazar en su propia pantalla. Esta prueba falla si alguien cambia `config/cobertura.php`
    | sin darse cuenta de eso, y el aviso es que hace falta publicar la app o aceptar el
    | desajuste a propósito.
    */
    expect(Ubicacion::localidades())->toBe([
        'San Miguel de Tucumán',
        'Yerba Buena',
        'Tafí Viejo',
        'Banda del Río Salí',
        'Alderetes',
    ]);

    // Y `getinicio` sigue devolviendo sólo el carrusel: la configuración NO se le colgó ahí,
    // que es la pantalla que esta app abre siempre. El alta ya está fijada más arriba y no se
    // repite: duplicar acá el cuerpo de 14 claves sería crear la segunda copia que este
    // archivo existe para evitar.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getinicio')
        ->assertOk()
        ->assertJsonMissingPath('cobertura')
        ->assertJsonMissingPath('configuracion');
});
