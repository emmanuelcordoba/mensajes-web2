<?php

use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Models\Rol;
use App\Models\User;
use App\Services\GoogleMaps;
use Illuminate\Support\Facades\Http;

/*
| La API de las direcciones que el cliente se guarda.
|
| ⚠️ **Es el primer endpoint de esta app sin un teléfono publicado que imponga la forma**, así
| que acá no hay un contrato heredado que respetar: lo que estos tests fijan es que no se vea
| la dirección de otro, que no entre una fuera de cobertura, que no queden dos principales, y
| que `clientes.direccion` —la que ve el operador en el panel— siga el movimiento.
|
| ⚠️ **Y fijan sobre todo que la localidad la decida GOOGLE y no el cuerpo de la petición.**
| Es la diferencia entre validar la cobertura y fingir que se valida: si el teléfono mandara la
| localidad, el servidor estaría comprobando contra lo que el propio cliente afirma. Google se
| simula con `Http::fake`, igual que en la API de integración.
*/

function unClienteConSusDirecciones(array $extra = []): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'direcciones-'.fake()->unique()->numerify('####').'@example.test',
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create(array_merge([
        'user_id' => $cuenta->id,
        'nombres' => 'Juan',
        'apellidos' => 'Pérez',
        'direccion' => 'Balcarce 100',
        'telefono' => '3815551234',
        'plataforma' => Cliente::PLATAFORMA_APP,
    ], $extra));
}

/** Un lugar como lo devuelve el Geocoding API cuando se le pregunta por un `place_id`. */
function unLugarDeGoogle(
    string $localidad = 'San Miguel de Tucumán',
    string $provincia = 'Tucumán',
    float $lat = -26.8255341,
    float $lon = -65.2237405,
): array {
    return [
        'status' => 'OK',
        'results' => [[
            'formatted_address' => 'San Luis 312, T4000 '.$localidad.', '.$provincia.', Argentina',
            'place_id' => 'ChIJ-el-que-se-pidio',
            'geometry' => ['location' => ['lat' => $lat, 'lng' => $lon]],
            'address_components' => [
                ['long_name' => $localidad, 'types' => ['locality', 'political']],
                ['long_name' => $provincia, 'types' => ['administrative_area_level_1', 'political']],
            ],
        ]],
    ];
}

/** Google contesta siempre lo mismo. */
function googleUbica(?array $lugar = null): void
{
    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response($lugar ?? unLugarDeGoogle())]);
}

/** El cuerpo que manda la app para guardar: un `place_id` y el texto que la persona vio. */
function laDireccionAGuardar(array $cambios = []): array
{
    return array_merge([
        'place_id' => 'ChIJ0000000000000001',
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'etiqueta' => 'Local',
    ], $cambios);
}

beforeEach(function () {
    config()->set('services.google.maps_servidor', 'la-clave-de-prueba');
});

// ------------------------------------------------------------------- listar

test('a client sees his own addresses, the main one first', function () {
    $cliente = unClienteConSusDirecciones();
    $otro = unClienteConSusDirecciones();

    DireccionCliente::factory()->for($cliente)->create(['etiqueta' => 'Depósito']);
    $principal = DireccionCliente::factory()->for($cliente)->principal()->create(['etiqueta' => 'Local']);
    DireccionCliente::factory()->for($otro)->create(['etiqueta' => 'Lo del vecino']);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'direcciones')
        ->assertJsonPath('direcciones.0.id', $principal->id)
        ->assertJsonPath('direcciones.0.principal', true)
        // ⚠️ El tope viaja en la respuesta para que la app no lo tenga escrito adentro.
        ->assertJsonPath('maximo', DireccionCliente::MAXIMO_POR_CLIENTE);

    expect($respuesta->json('direcciones.1.etiqueta'))->toBe('Depósito');
});

test('an address carries what the app needs to not geocode again', function () {
    $cliente = unClienteConSusDirecciones();

    DireccionCliente::factory()->for($cliente)->principal()->create([
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'San Miguel de Tucumán',
        'place_id' => 'ChIJ-con-el-que-se-rutea',
        'lat' => -26.8255341,
        'lon' => -65.2237405,
    ]);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones')
        ->assertOk()
        // El `place_id` y las coordenadas son lo que le ahorra a la app volver a preguntarle a
        // Google cuando el cliente elige una guardada en el alta.
        ->assertJsonPath('direcciones.0.place_id', 'ChIJ-con-el-que-se-rutea')
        ->assertJsonPath('direcciones.0.lat', -26.8255341)
        ->assertJsonPath('direcciones.0.lon', -65.2237405)
        // Y el texto de una línea, el mismo que guarda el pedido.
        ->assertJsonPath('direcciones.0.direccion', 'San Luis 312 3B, San Miguel de Tucumán')
        ->assertJsonPath('direcciones.0.en_cobertura', true);
});

test('an address that fell out of the coverage area says so instead of disappearing', function () {
    $cliente = unClienteConSusDirecciones();

    DireccionCliente::factory()->for($cliente)->fueraDeCobertura()->create();

    // La cobertura es configuración y puede cambiar después de que el cliente guardó. Sigue en
    // la lista, marcada: que desaparezca sin explicación parece un error de la app.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones')
        ->assertOk()
        ->assertJsonCount(1, 'direcciones')
        ->assertJsonPath('direcciones.0.en_cobertura', false);
});

// ------------------------------------------------------------------- guardar

test('saving an address takes the locality and the coordinates from Google', function () {
    $cliente = unClienteConSusDirecciones();

    googleUbica(unLugarDeGoogle(localidad: 'Yerba Buena', lat: -26.81, lon: -65.32));

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertCreated()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('direccion.localidad', 'Yerba Buena')
        ->assertJsonPath('direccion.provincia', 'Tucumán')
        ->assertJsonPath('direccion.lat', -26.81);

    $direccion = $cliente->direcciones()->sole();

    expect($direccion->localidad)->toBe('Yerba Buena')
        ->and($direccion->provincia)->toBe('Tucumán')
        ->and($direccion->lat)->toBe(-26.81)
        ->and($direccion->lon)->toBe(-65.32)
        ->and($direccion->place_id)->toBe('ChIJ0000000000000001')
        // El texto que la persona vio es el que mandó la app, no el `formatted_address`.
        ->and($direccion->calle_altura)->toBe('San Luis 312');
});

test('the body cannot decide where an address is', function () {
    $cliente = unClienteConSusDirecciones();

    googleUbica(unLugarDeGoogle(localidad: 'Alderetes', lat: -26.81, lon: -65.12));

    // ⚠️ Esto es el centro del asunto: una petición armada a mano afirma una localidad en
    // cobertura y coordenadas de otra provincia. Si el servidor le creyera, la dirección
    // quedaría guardada como válida y el alta la cotizaría sobre un punto que nadie revisó.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar([
            'localidad' => 'Yerba Buena',
            'provincia' => 'Buenos Aires',
            'lat' => -34.6,
            'lon' => -58.38,
        ]))
        ->assertCreated();

    $direccion = $cliente->direcciones()->sole();

    expect($direccion->localidad)->toBe('Alderetes')
        ->and($direccion->provincia)->toBe('Tucumán')
        ->and($direccion->lat)->toBe(-26.81);
});

test('the first address saved becomes the main one and reaches the panel', function () {
    $cliente = unClienteConSusDirecciones(['direccion' => 'Balcarce 100']);

    googleUbica();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertCreated()
        ->assertJsonPath('direccion.principal', true);

    // `clientes.direccion` es la que el operador ve y busca en el panel: no puede quedar
    // diciendo la vieja cuando el cliente ya tiene una verificada.
    expect($cliente->refresh()->direccion)->toBe('San Luis 312 3B, San Miguel de Tucumán');
});

test('the second one does not steal the main spot', function () {
    $cliente = unClienteConSusDirecciones();
    $primera = DireccionCliente::factory()->for($cliente)->principal()->create();

    googleUbica();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertCreated()
        ->assertJsonPath('direccion.principal', false);

    expect($cliente->refresh()->direccionPrincipal->is($primera))->toBeTrue();
});

test('an address outside the coverage area is refused, with the reason', function () {
    $cliente = unClienteConSusDirecciones();

    googleUbica(unLugarDeGoogle(localidad: 'Simoca'));

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertStatus(422)
        ->assertJsonPath('code', 422);

    // ⚠️ Un mensaje que diga qué pasó, y que nombre la zona que devolvió Google: guardar una
    // dirección fuera de cobertura sería una trampa, porque el cliente la elegiría y el alta
    // la rechazaría tres pantallas después.
    expect($respuesta->json('error'))->toContain('Simoca')
        ->and($respuesta->json('error'))->toContain('Yerba Buena');

    expect($cliente->direcciones()->count())->toBe(0);
});

test('a place Google does not know is refused without saving anything', function () {
    $cliente = unClienteConSusDirecciones();

    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response(['status' => 'ZERO_RESULTS'])]);

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertStatus(422)
        ->assertJsonPath('code', 422);

    expect($cliente->direcciones()->count())->toBe(0);
});

test('when the map is down nothing is saved and it is not the client fault', function () {
    $cliente = unClienteConSusDirecciones();

    Http::fake([GoogleMaps::GEOCODING.'*' => Http::response('', 500)]);

    // 503 y no 422: guardar necesita resolver el `place_id` y no hay a qué caer. Inventar la
    // localidad para poder guardar sería meter en la tabla justo lo que la tabla impide.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertStatus(503)
        ->assertJsonPath('code', 503);

    expect($cliente->direcciones()->count())->toBe(0);
});

test('the eleventh address is refused and the message says the limit', function () {
    $cliente = unClienteConSusDirecciones();

    DireccionCliente::factory()->for($cliente)->count(DireccionCliente::MAXIMO_POR_CLIENTE)->create();

    googleUbica();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar())
        ->assertStatus(422);

    expect($respuesta->json('error'))->toContain((string) DireccionCliente::MAXIMO_POR_CLIENTE);

    expect($cliente->direcciones()->count())->toBe(DireccionCliente::MAXIMO_POR_CLIENTE);
});

test('the same address is not saved twice, but two apartments in one tower are', function () {
    $cliente = unClienteConSusDirecciones();

    googleUbica();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar(['depto' => null]))
        ->assertCreated();

    // ⚠️ Se contesta el motivo y no un 500 del índice. Y el caso sin depto es el que hay que
    // probar: `where('depto', null)` no es verdadero nunca en SQL, así que una comprobación
    // ingenua dejaría pasar justo éste.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar(['depto' => null]))
        ->assertStatus(422)
        ->assertJsonPath('error', 'Esa dirección ya está entre las tuyas.');

    // El mismo lugar con otro depto es otra dirección para el cliente.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', laDireccionAGuardar(['depto' => '5C']))
        ->assertCreated();

    expect($cliente->direcciones()->count())->toBe(2);
});

test('the validation error comes in the shape the app paints under each field', function () {
    $cliente = unClienteConSusDirecciones();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones', ['calle_altura' => str_repeat('x', 41)])
        ->assertStatus(422)
        ->assertJsonPath('code', 422);

    // No el `{message, errors}` de Laravel: la app hace `error.error.error` y recorre las
    // claves por campo.
    expect($respuesta->json('error'))->toHaveKeys(['place_id', 'calle_altura']);
});

// ------------------------------------------------------------------- de otro

test('a client cannot see, move or delete the address of another one', function () {
    $cliente = unClienteConSusDirecciones();
    $otro = unClienteConSusDirecciones();
    $ajena = DireccionCliente::factory()->for($otro)->principal()->create();

    // 404 y no 403: un 403 confirma que existe, y los ids son correlativos.
    foreach ([
        fn () => $this->actingAs($cliente->user, 'sanctum')
            ->patchJson('/api/v2/clientesapp/direcciones/'.$ajena->id, ['etiqueta' => 'Mía ahora']),
        fn () => $this->actingAs($cliente->user, 'sanctum')
            ->postJson('/api/v2/clientesapp/direcciones/'.$ajena->id.'/principal'),
        fn () => $this->actingAs($cliente->user, 'sanctum')
            ->deleteJson('/api/v2/clientesapp/direcciones/'.$ajena->id),
    ] as $intento) {
        $intento()->assertStatus(404)->assertJsonPath('code', 404);
    }

    expect($ajena->fresh())->not->toBeNull()
        ->and($ajena->fresh()->etiqueta)->toBe($ajena->etiqueta)
        ->and($ajena->fresh()->principal)->toBeTrue();
});

// ------------------------------------------------------------------- la principal

test('marking an address as the main one moves it and the panel follows', function () {
    $cliente = unClienteConSusDirecciones();
    $vieja = DireccionCliente::factory()->for($cliente)->principal()->create();
    $nueva = DireccionCliente::factory()->for($cliente)->create([
        'calle_altura' => 'Muñecas 1500',
        'depto' => null,
        'localidad' => 'Yerba Buena',
    ]);

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones/'.$nueva->id.'/principal')
        ->assertOk()
        ->assertJsonPath('direccion.principal', true);

    expect($nueva->fresh()->principal)->toBeTrue()
        ->and($vieja->fresh()->principal)->toBeFalse()
        ->and($cliente->direcciones()->where('principal', true)->count())->toBe(1)
        ->and($cliente->refresh()->direccion)->toBe('Muñecas 1500, Yerba Buena');
});

test('marking the one that already is the main one changes nothing', function () {
    $cliente = unClienteConSusDirecciones();
    $principal = DireccionCliente::factory()->for($cliente)->principal()->create();

    // El mismo toque repetido: la app reintenta, y bajar y volver a subir la misma no puede
    // chocar contra el índice de una sola principal.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/direcciones/'.$principal->id.'/principal')
        ->assertOk();

    expect($cliente->direcciones()->where('principal', true)->count())->toBe(1)
        ->and($principal->fresh()->principal)->toBeTrue();
});

// ------------------------------------------------------------------- editar

test('the label and the apartment can be changed without searching again', function () {
    $cliente = unClienteConSusDirecciones();
    $direccion = DireccionCliente::factory()->for($cliente)->principal()->create([
        'etiqueta' => 'Local',
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'San Miguel de Tucumán',
    ]);

    $this->actingAs($cliente->user, 'sanctum')
        ->patchJson('/api/v2/clientesapp/direcciones/'.$direccion->id, [
            'etiqueta' => 'Depósito',
            'depto' => '5C',
        ])
        ->assertOk()
        ->assertJsonPath('direccion.etiqueta', 'Depósito');

    // El depto es parte del texto de una línea, así que la del panel tiene que cambiar también.
    expect($direccion->fresh()->depto)->toBe('5C')
        ->and($cliente->refresh()->direccion)->toBe('San Luis 312 5C, San Miguel de Tucumán');
});

test('changing only the label does not wipe the apartment', function () {
    $cliente = unClienteConSusDirecciones();
    $direccion = DireccionCliente::factory()->for($cliente)->create(['depto' => '3B']);

    // `sometimes`: lo que no viene en el cuerpo no se toca. Sin eso, la pantalla que sólo
    // renombra una dirección le borraría el depto.
    $this->actingAs($cliente->user, 'sanctum')
        ->patchJson('/api/v2/clientesapp/direcciones/'.$direccion->id, ['etiqueta' => 'Casa'])
        ->assertOk();

    expect($direccion->fresh()->depto)->toBe('3B')
        ->and($direccion->fresh()->etiqueta)->toBe('Casa');
});

test('an apartment cannot be changed into one the client already has', function () {
    $cliente = unClienteConSusDirecciones();
    $torre = 'ChIJ-la-misma-torre';

    DireccionCliente::factory()->for($cliente)->create(['place_id' => $torre, 'depto' => '5C']);
    $otra = DireccionCliente::factory()->for($cliente)->create(['place_id' => $torre, 'depto' => '3B']);

    $this->actingAs($cliente->user, 'sanctum')
        ->patchJson('/api/v2/clientesapp/direcciones/'.$otra->id, ['depto' => '5C'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'Ya tenés guardada esa dirección con ese departamento.');

    expect($otra->fresh()->depto)->toBe('3B');
});

// ------------------------------------------------------------------- borrar

test('deleting the main address promotes another one', function () {
    $cliente = unClienteConSusDirecciones();
    $vieja = DireccionCliente::factory()->for($cliente)->create([
        'calle_altura' => 'Muñecas 1500',
        'depto' => null,
        'localidad' => 'Yerba Buena',
    ]);
    $principal = DireccionCliente::factory()->for($cliente)->principal()->create();

    $this->actingAs($cliente->user, 'sanctum')
        ->deleteJson('/api/v2/clientesapp/direcciones/'.$principal->id)
        ->assertOk()
        ->assertJsonPath('ok', true);

    // No puede quedar sin principal: la app ofrece una primero y el panel ve una.
    expect($principal->fresh()->deleted_at)->not->toBeNull()
        ->and($vieja->fresh()->principal)->toBeTrue()
        ->and($cliente->refresh()->direccion)->toBe('Muñecas 1500, Yerba Buena');
});

test('deleting the only address leaves the panel with the last good text', function () {
    $cliente = unClienteConSusDirecciones();
    $unica = DireccionCliente::factory()->for($cliente)->principal()->create([
        'calle_altura' => 'San Luis 312',
        'depto' => null,
        'localidad' => 'San Miguel de Tucumán',
    ]);

    // Lo que la principal ya escribió en el panel.
    $cliente->forceFill(['direccion' => 'San Luis 312, San Miguel de Tucumán'])->save();

    $this->actingAs($cliente->user, 'sanctum')
        ->deleteJson('/api/v2/clientesapp/direcciones/'.$unica->id)
        ->assertOk();

    // ⚠️ `clientes.direccion` es `required` y el panel la necesita —la busca
    // `ClienteController`, la pide `AsignarCadeteRequest`—: queda como estaba en vez de vacía.
    expect($cliente->direcciones()->count())->toBe(0)
        ->and($cliente->refresh()->direccion)->toBe('San Luis 312, San Miguel de Tucumán');
});

test('deleting the same address twice does not touch anything the second time', function () {
    $cliente = unClienteConSusDirecciones();
    $direccion = DireccionCliente::factory()->for($cliente)->principal()->create();

    $this->actingAs($cliente->user, 'sanctum')
        ->deleteJson('/api/v2/clientesapp/direcciones/'.$direccion->id)
        ->assertOk();

    // Un teléfono repite: se toca dos veces, se corta la red y la app reintenta. La relación
    // excluye los borrados lógicos, así que el segundo no encuentra nada.
    $this->actingAs($cliente->user, 'sanctum')
        ->deleteJson('/api/v2/clientesapp/direcciones/'.$direccion->id)
        ->assertStatus(404);
});

// ------------------------------------------------------------------- la puerta

test('the addresses need a token and the client app role', function () {
    $cliente = unClienteConSusDirecciones();

    $this->getJson('/api/v2/clientesapp/direcciones')->assertStatus(401);

    // El mismo guard lo usan la app del cadete y la integración, así que el rol se exige
    // además del token. Ver SEC-13.
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);
    $ajeno = User::factory()->create(['rol_id' => $rol->id, 'email' => 'cadete-curioso@example.test']);

    $this->actingAs($ajeno, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones')
        ->assertStatus(403);

    expect($cliente->user)->not->toBeNull();
});
