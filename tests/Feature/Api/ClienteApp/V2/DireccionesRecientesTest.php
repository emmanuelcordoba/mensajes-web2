<?php

use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\DireccionesRecientes;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/*
| Las direcciones recientes: los lugares que el cliente ya usó, para ofrecérselos en el alta.
|
| ⚠️ **No hay tabla nueva.** Salen de las paradas de sus propios pedidos, que es lo que 3/8
| empezó a guardar, y por eso lo que se prueba acá es sobre todo la consulta: que un lugar
| aparezca una vez y no cuatro, que el orden sea por último uso, que no se cuele el pedido de
| otro cliente, y que las que el cliente ya guardó no se muestren dos veces.
|
| ⚠️ **Y que un pedido sin punto no aparezca.** Son los 971.357 que ya existen más todos los
| que siga mandando la app publicada: sin `place_id` no se puede deduplicar por lugar ni cotizar
| sin volver a geocodificar, o sea que no serviría para lo único que esta lista hace.
*/

function unClienteQueYaPidio(array $extra = []): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'recientes-'.fake()->unique()->numerify('####').'@example.test',
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create(array_merge([
        'user_id' => $cuenta->id,
        'plataforma' => Cliente::PLATAFORMA_APP,
    ], $extra));
}

/**
 * Un pedido del cliente con sus paradas.
 *
 * `$paradas` es una lista de atributos; el orden de la lista es el `orden` de la parada, así
 * que el primero es el origen.
 */
function unPedidoCon(Cliente $cliente, array $paradas, ?CarbonInterface $cuando = null): Pedido
{
    $pedido = Pedido::factory()->create([
        'cliente_id' => $cliente->id,
        'nombre_cliente' => null,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
        'created_at' => $cuando ?? now(),
    ]);

    foreach (array_values($paradas) as $indice => $atributos) {
        ParadaPedido::factory()->create(array_merge([
            'pedido_id' => $pedido->id,
            'orden' => ParadaPedido::ORDEN_DEL_ORIGEN + $indice,
        ], $atributos));
    }

    return $pedido;
}

/** Una parada con punto, con el `place_id` que se le pida. */
function unLugar(string $placeId, array $extra = []): array
{
    return array_merge([
        'place_id' => $placeId,
        'lat' => -26.8255341,
        'lon' => -65.2237405,
        'calle_altura' => 'San Luis 312',
        'localidad' => 'San Miguel de Tucumán',
    ], $extra);
}

function recientesDe(Cliente $cliente): array
{
    return test()->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones/recientes')
        ->assertOk()
        ->json('recientes');
}

// ------------------------------------------------------------------ la consulta

test('a client who never ordered gets an empty list', function () {
    $cliente = unClienteQueYaPidio();

    expect(recientesDe($cliente))->toBe([]);
});

test('the places used come back, the most recently used first', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-el-viejo')], now()->subDays(10));
    unPedidoCon($cliente, [unLugar('ChIJ-el-del-medio')], now()->subDays(3));
    unPedidoCon($cliente, [unLugar('ChIJ-el-de-ayer')], now()->subDay());

    // Por último uso y no por frecuencia: lo de ayer es más probable que lo de hace diez días.
    expect(array_column(recientesDe($cliente), 'place_id'))
        ->toBe(['ChIJ-el-de-ayer', 'ChIJ-el-del-medio', 'ChIJ-el-viejo']);
});

test('both ends of an order count, because the client used the two', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-de-donde-salio'), unLugar('ChIJ-a-donde-fue')]);

    expect(array_column(recientesDe($cliente), 'place_id'))
        ->toHaveCount(2)
        ->toContain('ChIJ-de-donde-salio')
        ->toContain('ChIJ-a-donde-fue');
});

test('the same place used four times appears once, with its latest use', function () {
    $cliente = unClienteQueYaPidio();

    foreach ([20, 9, 4, 1] as $haceCuantosDias) {
        unPedidoCon($cliente, [unLugar('ChIJ-su-local')], now()->subDays($haceCuantosDias));
    }

    $recientes = recientesDe($cliente);

    // Sin deduplicar, un cliente que sale siempre de su local vería su local cuatro veces y
    // ningún otro lugar: la lista no serviría para nada.
    expect($recientes)->toHaveCount(1)
        ->and($recientes[0]['place_id'])->toBe('ChIJ-su-local')
        ->and($recientes[0]['usada_en'])->toBe(now()->subDay()->format('Y-m-d H:i:s'));
});

test('two apartments in the same tower are two places', function () {
    $cliente = unClienteQueYaPidio();

    // ⚠️ Comparten el `place_id` de Google y son dos lugares distintos para el cliente. Es la
    // misma clave que usa el índice que impide guardar dos veces la misma dirección.
    unPedidoCon($cliente, [unLugar('ChIJ-la-torre', ['depto' => '3B'])], now()->subDays(2));
    unPedidoCon($cliente, [unLugar('ChIJ-la-torre', ['depto' => '5A'])], now()->subDay());

    expect(array_column(recientesDe($cliente), 'depto'))->toBe(['5A', '3B']);
});

test('an order with no point does not show up', function () {
    $cliente = unClienteQueYaPidio();

    // Es lo que manda la app publicada y lo que tienen los 971.357 pedidos que ya existen: la
    // dirección desarmada, sin punto. Sin `place_id` no se puede deduplicar por lugar ni
    // cotizar sin volver a geocodificar.
    unPedidoCon($cliente, [[
        'calle_altura' => 'Muñecas 500',
        'localidad' => 'Yerba Buena',
        'lat' => null,
        'lon' => null,
        'place_id' => null,
    ]]);

    expect(recientesDe($cliente))->toBe([]);
});

test('a cancelled order does not offer its destination', function () {
    $cliente = unClienteQueYaPidio();

    $pedido = unPedidoCon($cliente, [unLugar('ChIJ-el-que-cancelo')]);
    $pedido->delete();

    // Cancelar es un borrado lógico. La dirección existió, pero la lista mira hacia adelante y
    // ofrecerle el destino de un pedido que él mismo canceló es raro.
    expect(recientesDe($cliente))->toBe([]);
});

test('the places of another client are not mine', function () {
    $mio = unClienteQueYaPidio();
    $otro = unClienteQueYaPidio();

    unPedidoCon($otro, [unLugar('ChIJ-el-del-otro')]);
    unPedidoCon($mio, [unLugar('ChIJ-el-mio')]);

    expect(array_column(recientesDe($mio), 'place_id'))->toBe(['ChIJ-el-mio']);
});

test('the list is capped, because it is a list to tap and not a history', function () {
    $cliente = unClienteQueYaPidio();

    foreach (range(1, DireccionesRecientes::CUANTAS + 4) as $cuantos) {
        unPedidoCon($cliente, [unLugar('ChIJ-lugar-'.$cuantos)], now()->subDays($cuantos));
    }

    expect(recientesDe($cliente))->toHaveCount(DireccionesRecientes::CUANTAS);
});

// --------------------------------------------------- las que ya están guardadas

test('a place already saved as an address is not offered again', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-la-que-guardo')]);
    unPedidoCon($cliente, [unLugar('ChIJ-la-que-no')]);

    DireccionCliente::factory()->create([
        'cliente_id' => $cliente->id,
        'place_id' => 'ChIJ-la-que-guardo',
        'depto' => null,
    ]);

    // Mostrar lo mismo dos veces en la misma pantalla, una vez con nombre y otra sin, es peor
    // que no mostrarlo.
    expect(array_column(recientesDe($cliente), 'place_id'))->toBe(['ChIJ-la-que-no']);
});

test('saving one apartment does not hide the other one in the same tower', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-la-torre', ['depto' => '3B'])]);
    unPedidoCon($cliente, [unLugar('ChIJ-la-torre', ['depto' => '5A'])]);

    DireccionCliente::factory()->create([
        'cliente_id' => $cliente->id,
        'place_id' => 'ChIJ-la-torre',
        'depto' => '3B',
    ]);

    // ⚠️ Esto es lo que se rompería excluyendo por `place_id` solo: el cliente que guarda una
    // oficina de la torre dejaría de ver las otras entre sus recientes para siempre.
    expect(array_column(recientesDe($cliente), 'depto'))->toBe(['5A']);
});

test('a saved address that was deleted stops hiding the recent one', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-la-que-guardo')]);

    $guardada = DireccionCliente::factory()->create([
        'cliente_id' => $cliente->id,
        'place_id' => 'ChIJ-la-que-guardo',
        'depto' => null,
    ]);

    expect(recientesDe($cliente))->toBe([]);

    $guardada->delete();

    // El borrado es lógico y la fila sigue ahí: el filtro tiene que mirar `deleted_at`, o el
    // lugar quedaría escondido para siempre después de guardarlo y borrarlo una vez.
    expect(array_column(recientesDe($cliente), 'place_id'))->toBe(['ChIJ-la-que-guardo']);
});

test('the saved address of another client does not hide my recent one', function () {
    $mio = unClienteQueYaPidio();
    $otro = unClienteQueYaPidio();

    unPedidoCon($mio, [unLugar('ChIJ-un-lugar-conocido')]);

    DireccionCliente::factory()->create([
        'cliente_id' => $otro->id,
        'place_id' => 'ChIJ-un-lugar-conocido',
        'depto' => null,
    ]);

    expect(array_column(recientesDe($mio), 'place_id'))->toBe(['ChIJ-un-lugar-conocido']);
});

// ------------------------------------------------------------------- la respuesta

test('each recent address carries what the alta needs and nothing it cannot know', function () {
    $cliente = unClienteQueYaPidio();

    unPedidoCon($cliente, [unLugar('ChIJ-un-lugar', [
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'Yerba Buena',
    ])], Carbon::parse('2026-11-20 14:05:00'));

    $reciente = recientesDe($cliente)[0];

    expect($reciente)->toHaveKeys([
        'calle_altura', 'depto', 'localidad', 'direccion', 'lat', 'lon', 'place_id', 'usada_en',
    ])
        ->and($reciente['calle_altura'])->toBe('San Luis 312')
        ->and($reciente['depto'])->toBe('3B')
        // El texto de una línea con el mismo formato que `pedidos.direccion` y que las
        // guardadas, así el cliente lee lo mismo en los tres lados.
        ->and($reciente['direccion'])->toBe('San Luis 312 3B, Yerba Buena')
        ->and($reciente['lat'])->toBe(-26.8255341)
        // La fecha en el formato de las apps, no en ISO.
        ->and($reciente['usada_en'])->toBe('2026-11-20 14:05:00');

    // ⚠️ **Y NO trae `en_cobertura`**, al revés que una dirección guardada. Acá la localidad es
    // la que escribió la persona en el alta y no se guarda provincia, así que el criterio de
    // cobertura está incompleto: emitirlo calculado con la provincia de la configuración sería
    // afirmar algo que nadie comprobó, justo en el campo que la app usa para habilitar la
    // opción. Lo decide la cotización cuando el cliente la elige.
    expect($reciente)->not->toHaveKey('en_cobertura')
        // Tampoco `id` ni `principal`: no es una fila que el cliente administre.
        ->and($reciente)->not->toHaveKey('id')
        ->and($reciente)->not->toHaveKey('principal');
});

test('recientes needs a token and the client app role', function () {
    $this->getJson('/api/v2/clientesapp/direcciones/recientes')->assertUnauthorized();

    $cadete = User::factory()->create([
        'rol_id' => Rol::query()->firstOrCreate(
            ['rol' => Rol::CADETE],
            ['display_rol' => 'Cadete']
        )->id,
        'email_verified_at' => now(),
    ]);

    $this->actingAs($cadete, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones/recientes')
        ->assertForbidden();
});

test('the route does not get eaten by the one with the id', function () {
    $cliente = unClienteQueYaPidio();

    // `direcciones/{direccion}` sólo acepta números, pero el orden en el archivo de rutas es
    // lo que lo sostiene si eso cambia: esta prueba falla si alguien las da vuelta.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/direcciones/recientes')
        ->assertOk()
        ->assertJsonPath('ok', true);
});
