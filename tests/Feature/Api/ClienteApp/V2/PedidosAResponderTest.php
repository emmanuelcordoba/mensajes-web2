<?php

use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\PedidoDelClienteApp;

/*
| Los pedidos que esperan que el cliente conteste.
|
| ⚠️ El problema que resuelve: la central cotiza un pedido y el cliente se enteraba sólo si
| entraba a la pestaña de Pedidos y refrescaba. La notificación push sale —ver
| `NotificacionesAlTelefono::pedidoCotizado()`—, pero con la app abierta Android no la dibuja,
| y la app no hacía nada con ella. Con esto la pantalla de inicio lo avisa y la pestaña lleva
| el punto.
|
| Lo que estos tests fijan es QUÉ cuenta como «esperando respuesta», que es la decisión del
| endpoint: un pedido que el cliente ya aceptó no espera nada de él, y uno sin cotizar nos
| espera a nosotros.
*/

function unClienteQuePreguntaQueEspera(string $email = 'a-responder@example.test'): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => $email,
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create([
        'user_id' => $cuenta->id,
        'plataforma' => Cliente::PLATAFORMA_APP,
    ]);
}

function unPedidoQueEspera(Cliente $cliente, string $estado, array $extra = []): Pedido
{
    return Pedido::factory()->create(array_merge([
        'cliente_id' => $cliente->id,
        'cadete_id' => null,
        'estado' => $estado,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
        'valor' => '3000.00',
    ], $extra));
}

test('a quoted order is waiting for the client, with its number and its price', function () {
    $cliente = unClienteQuePreguntaQueEspera();
    $pedido = unPedidoQueEspera($cliente, Pedido::ESTADO_COTIZADO, ['valor' => '4500.00']);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('cuantos', 1);

    // Número y precio, porque es lo que la pantalla de inicio dibuja para decir de qué habla,
    // y el `_id` porque es a dónde lleva al tocarlo.
    $respuesta->assertJsonPath('pedidos.0._id', (string) $pedido->id)
        ->assertJsonPath('pedidos.0.valor', '4500')
        ->assertJsonPath('pedidos.0.estado', Pedido::ESTADO_COTIZADO);
});

test('an order the client already accepted is not waiting for them', function () {
    // ⚠️ Es la decisión del endpoint. «Aceptado» está en `SE_PUEDE_ACEPTAR` —aceptar de nuevo
    // no es un error— pero no espera nada del cliente: espera a la central. Avisarle sería
    // mandarlo a una pantalla donde no hay nada que tocar.
    $cliente = unClienteQuePreguntaQueEspera();
    unPedidoQueEspera($cliente, Pedido::ESTADO_ACEPTADO);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('cuantos', 0)
        ->assertJsonCount(0, 'pedidos');
});

test('an order still without a price is waiting for us, not for them', function () {
    $cliente = unClienteQuePreguntaQueEspera();
    unPedidoQueEspera($cliente, Pedido::ESTADO_SIN_ASIGNAR, ['valor' => null]);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('cuantos', 0);
});

test('an order in the street or already delivered is not waiting either', function (string $estado) {
    $cliente = unClienteQuePreguntaQueEspera();
    unPedidoQueEspera($cliente, $estado);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('cuantos', 0);
})->with([
    'asignado' => [Pedido::ESTADO_ASIGNADO],
    'en curso' => [Pedido::ESTADO_EN_CURSO],
    'finalizado' => [Pedido::ESTADO_FINALIZADO],
]);

test('it only answers with the orders of the client who asks', function () {
    // El mismo cuidado que los tres endpoints de la V1: ahí el binding resuelve cualquier
    // pedido y por eso comprueban de quién es. Acá la consulta arranca del cliente del token,
    // que es lo que hace que no haya nada que recordar.
    $mio = unClienteQuePreguntaQueEspera();
    $ajeno = unClienteQuePreguntaQueEspera('otro-a-responder@example.test');

    unPedidoQueEspera($ajeno, Pedido::ESTADO_COTIZADO);

    $this->actingAs($mio->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('cuantos', 0);
});

test('the newest comes first, and there is a cap', function () {
    $cliente = unClienteQuePreguntaQueEspera();

    $viejo = unPedidoQueEspera($cliente, Pedido::ESTADO_COTIZADO, [
        'created_at' => now()->subDays(2),
    ]);
    $nuevo = unPedidoQueEspera($cliente, Pedido::ESTADO_COTIZADO, [
        'created_at' => now(),
    ]);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertOk()
        ->assertJsonPath('cuantos', 2);

    $respuesta->assertJsonPath('pedidos.0._id', (string) $nuevo->id)
        ->assertJsonPath('pedidos.1._id', (string) $viejo->id);

    // Y el tope existe, para que esto no pueda convertirse en una consulta grande.
    expect(PedidoDelClienteApp::TOPE_A_RESPONDER)->toBe(20);
});

test('without a token there is no answer', function () {
    // Es la misma puerta que el resto de la V2, y se comprueba acá porque una ruta nueva es
    // la forma de dejar una abierta sin que nadie lo note. Ver SEC-13.
    $this->getJson('/api/v2/clientesapp/pedidos/a-responder')->assertUnauthorized();
});

test('an account that is not a client app cannot ask', function () {
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::EMPLEADO], ['display_rol' => 'Empleado']);
    $empleado = User::factory()->create(['rol_id' => $rol->id, 'email_verified_at' => now()]);

    $this->actingAs($empleado, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/a-responder')
        ->assertForbidden();
});
