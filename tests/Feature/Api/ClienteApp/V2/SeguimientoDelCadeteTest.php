<?php

use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\LogEstadoPedido;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Support\PuntoDelCadete;
use App\Support\SeguimientoDelPedido;

/*
| Dónde está el cadete, como lo ve el cliente dueño del pedido.
|
| Lo que estos tests fijan es el RECORTE, que es toda la decisión del endpoint: a quién se le
| muestra, en qué estado, por cuánto tiempo y con qué antigüedad. Es lo único que impide que
| un comercio siga viendo a una persona después de que el viaje terminó.
*/

function unClienteQueSigueSuPedido(string $email = 'seguimiento@example.test'): Cliente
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

/** Un cadete que viene mandando su posición, o uno que no manda nada. */
function unCadeteQueManda(?int $haceMinutos = 1): Cadete
{
    if ($haceMinutos === null) {
        return Cadete::factory()->create([
            'ubicacion_lat' => null,
            'ubicacion_lon' => null,
            'ubicacion_actualizada_en' => null,
        ]);
    }

    return Cadete::factory()->create([
        'ubicacion_lat' => -26.8301,
        'ubicacion_lon' => -65.2038,
        'ubicacion_actualizada_en' => now()->subMinutes($haceMinutos),
    ]);
}

/**
 * Un pedido en marcha, con su registro de cuándo pasó a En curso.
 *
 * ⚠️ El registro hace falta: la ventana se cuenta desde ahí y no desde `updated_at`.
 */
function unPedidoEnMarcha(
    Cliente $cliente,
    ?Cadete $cadete = null,
    string $estado = Pedido::ESTADO_EN_CURSO,
    int $enCursoHaceHoras = 0,
): Pedido {
    $pedido = Pedido::factory()->create([
        'cliente_id' => $cliente->id,
        'cadete_id' => $cadete?->id,
        'estado' => $estado,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
    ]);

    $registro = LogEstadoPedido::query()->create([
        'pedido_id' => $pedido->id,
        'cadete_id' => $cadete?->id,
        'estado' => Pedido::ESTADO_EN_CURSO,
        'plataforma_origen' => LogEstadoPedido::CADETE_APP,
    ]);

    // ⚠️ Con un UPDATE y no en el `create()`: `created_at` no está entre los campos
    // asignables del modelo, así que ahí adentro se pisaba con `now()` y el pedido «tomado
    // hace cinco horas» nacía recién tomado, con lo cual el test del tope pasaba por el
    // motivo equivocado.
    LogEstadoPedido::query()
        ->whereKey($registro->id)
        ->update(['created_at' => now()->subHours($enCursoHaceHoras)]);

    return $pedido;
}

function elSeguimientoDe(Pedido $pedido, Cliente $cliente)
{
    return test()->actingAs($cliente->user, 'sanctum')
        ->getJson("/api/v2/clientesapp/pedidos/{$pedido->id}/seguimiento");
}

test('the client sees where the courier is while the order is under way', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(1);
    $pedido = unPedidoEnMarcha($cliente, $cadete);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('seguimiento.estado', Pedido::ESTADO_EN_CURSO)
        ->assertJsonPath('seguimiento.motivo', null)
        ->assertJsonPath('seguimiento.cadete.lat', -26.8301)
        ->assertJsonPath('seguimiento.cadete.lon', -65.2038)
        ->assertJsonPath('seguimiento.cadete.hace_minutos', 1)
        ->assertJsonPath('seguimiento.cadete.vieja', false);
});

/*
| ⚠️ Lo que NO viaja importa tanto como lo que viaja: el endpoint no puede ser un segundo
| lugar donde recortar qué sabe el cliente del cadete. El nombre, el móvil y la foto ya van en
| el detalle del pedido, y ahí está el recorte.
*/
test('the tracking payload says nothing about who the courier is', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(1);
    $pedido = unPedidoEnMarcha($cliente, $cadete);

    $cadeteEnLaRespuesta = elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->json('seguimiento.cadete');

    expect(array_keys($cadeteEnLaRespuesta))
        ->toEqualCanonicalizing(['lat', 'lon', 'hace_minutos', 'vieja']);
});

test('a stale position travels, flagged as stale', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(PuntoDelCadete::MINUTOS_PARA_QUEDAR_VIEJA + 5);
    $pedido = unPedidoEnMarcha($cliente, $cadete);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.cadete.vieja', true)
        ->assertJsonPath(
            'seguimiento.minutos_para_quedar_vieja',
            PuntoDelCadete::MINUTOS_PARA_QUEDAR_VIEJA,
        );
});

test('an order that is not under way says so instead of showing a position', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(1);
    $pedido = unPedidoEnMarcha($cliente, $cadete, Pedido::ESTADO_FINALIZADO);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.cadete', null)
        ->assertJsonPath('seguimiento.motivo', SeguimientoDelPedido::MOTIVO_NO_EN_CURSO);
});

/*
| ⚠️ Éste es el test del tope: hay 855 pedidos que quedaron En curso y nadie finalizó nunca.
| Sin esto, cada uno deja la posición de un cadete visible para siempre.
*/
test('an order left under way for too long stops being trackable', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(1);
    $pedido = unPedidoEnMarcha(
        $cliente,
        $cadete,
        enCursoHaceHoras: SeguimientoDelPedido::HORAS_DE_VENTANA + 1,
    );

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.cadete', null)
        ->assertJsonPath('seguimiento.motivo', SeguimientoDelPedido::MOTIVO_VENCIDO);
});

/*
| ⚠️ Sin registro de cuándo pasó a En curso no sabemos desde cuándo está así, y se trata como
| vencido: son los pedidos que alguien movió a mano en la base.
*/
test('an order with no record of when it started is treated as expired', function () {
    $cliente = unClienteQueSigueSuPedido();
    $cadete = unCadeteQueManda(1);

    $pedido = Pedido::factory()->create([
        'cliente_id' => $cliente->id,
        'cadete_id' => $cadete->id,
        'estado' => Pedido::ESTADO_EN_CURSO,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
    ]);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.motivo', SeguimientoDelPedido::MOTIVO_VENCIDO);
});

/*
| ⚠️ El cadete que trabaja desde el panel no tiene la app ni manda posiciones. La pantalla
| tiene que poder decirlo, y por eso es un motivo y no un error.
*/
test('a courier who sends no position is reported, not hidden behind an error', function () {
    $cliente = unClienteQueSigueSuPedido();
    $pedido = unPedidoEnMarcha($cliente, unCadeteQueManda(null));

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.cadete', null)
        ->assertJsonPath('seguimiento.motivo', SeguimientoDelPedido::MOTIVO_SIN_POSICION);
});

test('an order under way with no courier at all is reported the same way', function () {
    $cliente = unClienteQueSigueSuPedido();
    $pedido = unPedidoEnMarcha($cliente, null);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.motivo', SeguimientoDelPedido::MOTIVO_SIN_POSICION);
});

/*
| ⚠️ **404 y no 403**, como los tres endpoints del detalle: un 403 confirma que el pedido
| existe, y los ids son correlativos. Es el test que impide que esto se convierta en una forma
| de seguir a un cadete cualquiera poniendo números.
*/
test('someone else\'s order is a 404, not a position', function () {
    $mio = unClienteQueSigueSuPedido('mio@example.test');
    $ajeno = unClienteQueSigueSuPedido('ajeno@example.test');

    $pedido = unPedidoEnMarcha($ajeno, unCadeteQueManda(1));

    elSeguimientoDe($pedido, $mio)->assertNotFound();
});

test('the destination travels when the order has coordinates for it', function () {
    $cliente = unClienteQueSigueSuPedido();
    $pedido = unPedidoEnMarcha($cliente, unCadeteQueManda(1));

    $pedido->paradas()->createMany([
        [
            'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
            'calle_altura' => 'San Martín 623',
            'lat' => -26.8300,
            'lon' => -65.2000,
        ],
        [
            'orden' => ParadaPedido::ORDEN_DEL_ORIGEN + 1,
            'calle_altura' => 'Córdoba 100',
            'lat' => -26.8400,
            'lon' => -65.2100,
        ],
    ]);

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.destino.lat', -26.84)
        ->assertJsonPath('seguimiento.destino.lon', -65.21);
});

/*
| ⚠️ Y casi siempre no hay: 43 pedidos de 971.360 tienen paradas con coordenadas. El mapa
| muestra el punto del cadete solo, que es igual lo que se vino a mirar.
*/
test('an order without stops still tracks the courier, with no destination', function () {
    $cliente = unClienteQueSigueSuPedido();
    $pedido = unPedidoEnMarcha($cliente, unCadeteQueManda(1));

    elSeguimientoDe($pedido, $cliente)
        ->assertOk()
        ->assertJsonPath('seguimiento.destino', null)
        ->assertJsonPath('seguimiento.motivo', null);
});
