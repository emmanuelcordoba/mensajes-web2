<?php

use App\Jobs\CancelarPedidoSinConfirmar;
use App\Models\Cadete;
use App\Models\LogEstadoPedido;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\PedidoDelCadete;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/*
| Los cambios de estado del pedido cuando hay DOS que lo tocan a la vez.
|
| ⚠️ **Todo lo de acá pasa sólo con dos actores**, y por eso el resto de la suite no lo veía:
| cada archivo prueba un camino con uno solo —el cadete que acepta, el operador que asigna— y
| estos errores aparecen cuando el panel y el teléfono, o dos operadores, caen sobre el mismo
| pedido. Son los que se reportaban como «el pedido se canceló solo» y «me sacaron el pedido».
|
| Los cuatro agujeros que cierran estas pruebas:
|
|  1. El reloj de los cinco minutos miraba el estado y no a quién se le había dado el pedido,
|     así que el reloj del cadete anterior cancelaba la asignación del siguiente.
|  2. Asignar desde el panel no miraba el estado del pedido: se podía pisar una asignación
|     ajena, o revivir uno ya finalizado.
|  3. `aceptar()` y `rechazar()` condicionaban por estado pero no por cadete.
|  4. `aceptar()` escribía el pedido, el cadete y el log sueltos, sin transacción.
*/

function unMovilDeLaApp(int $movil, string $estado = Cadete::ESTADO_ACTIVO_APP): Cadete
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);

    $usuario = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'movil'.$movil.'@example.test',
    ]);

    return Cadete::factory()->create([
        'user_id' => $usuario->id,
        'numero_movil' => $movil,
        'estado' => $estado,
        'orden_cola' => 100,
        'modalidad_cobranza' => Cadete::COBRANZA_SEMANAL,
        'cobranza_saldo' => '5000.00',
    ]);
}

function unPedidoDadoA(Cadete $cadete): Pedido
{
    return Pedido::factory()->create([
        'cadete_id' => $cadete->id,
        'estado' => Pedido::ESTADO_ASIGNADO,
        'plataforma_origen' => Pedido::PLATAFORMA_WEB,
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
    ]);
}

/** Lo mínimo que el modal de la lista de espera manda: exige dirección y valor. */
function loQueMandaElModalDeAsignar(array $extra = []): array
{
    return array_merge([
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
        'retorno_origen' => false,
    ], $extra);
}

// --------------------------------------------- 1. el reloj de los cinco minutos

test('the clock of the first cadete does not cancel what already belongs to the second', function () {
    // ⚠️ Éste es el error que se veía desde afuera como «el pedido se canceló solo»:
    //   t=0  se le asigna al móvil A   → reloj A vence a t=5
    //   t=1  A lo rechaza              → vuelve a la cola
    //   t=2  se le asigna al móvil B   → reloj B vence a t=7
    //   t=5  vence el reloj A          → veía «Asignado» y lo cancelaba
    // B perdía el pedido a los tres minutos de tenerlo, con el aviso de «lo perdiste».
    $primero = unMovilDeLaApp(11);
    $segundo = unMovilDeLaApp(22);

    $pedido = unPedidoDadoA($primero);

    // El primero lo suelta y la oficina se lo da al segundo.
    (new PedidoDelCadete)->rechazar($pedido, $primero);
    $pedido->refresh();
    $pedido->estado = Pedido::ESTADO_ASIGNADO;
    $pedido->cadete()->associate($segundo)->save();

    // Y recién entonces vence el reloj del primero.
    (new CancelarPedidoSinConfirmar($pedido, $primero->id))->handle();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO)
        ->and($pedido->fresh()->cadete_id)->toBe($segundo->id);
});

test('the clock cancels the assignment it was made for', function () {
    $cadete = unMovilDeLaApp(11);
    $pedido = unPedidoDadoA($cadete);

    (new CancelarPedidoSinConfirmar($pedido, $cadete->id))->handle();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_CANCELADO)
        ->and($pedido->fresh()->cadete_id)->toBeNull()
        // El log dice quién lo perdió, aunque la fila ya no lo nombre.
        ->and(LogEstadoPedido::query()->where('pedido_id', $pedido->id)->value('cadete_id'))
        ->toBe($cadete->id);
});

test('the clock does not cancel an order the cadete had already accepted', function () {
    // ⚠️ El caso del límite exacto: el «aceptar» entraba entre la lectura y el guardado del
    // trabajo, y el pedido quedaba Cancelado sin cadete mientras el cadete seguía en
    // `con-pedido-app` con un pedido en curso que ya no existía.
    $cadete = unMovilDeLaApp(11);
    $pedido = unPedidoDadoA($cadete);

    (new PedidoDelCadete)->aceptar($pedido, $cadete);
    (new CancelarPedidoSinConfirmar($pedido, $cadete->id))->handle();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_EN_CURSO)
        ->and($pedido->fresh()->cadete_id)->toBe($cadete->id)
        ->and($cadete->fresh()->estado)->toBe(Cadete::ESTADO_CON_PEDIDO_APP);
});

// ------------------------------------------------- 2. asignar desde el panel

test('a second operator does not take the order away from the first', function () {
    // Dos operadores con la lista de espera abierta, sobre la misma fila. Antes ganaba el
    // último: el móvil del primero se quedaba con el aviso en el teléfono y sin pedido.
    Queue::fake();

    $primero = unMovilDeLaApp(11);
    $segundo = unMovilDeLaApp(22);
    $pedido = Pedido::factory()->create([
        'estado' => Pedido::ESTADO_SIN_ASIGNAR,
        'plataforma_origen' => Pedido::PLATAFORMA_WEB,
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
    ]);

    $operador = usuarioCon(Rol::EMPLEADO);

    $this->actingAs($operador)
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModalDeAsignar([
            'cadete_id' => $primero->id,
        ]));

    $this->actingAs($operador)
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModalDeAsignar([
            'cadete_id' => $segundo->id,
        ]))
        ->assertSessionHas('danger');

    expect($pedido->fresh()->cadete_id)->toBe($primero->id)
        ->and($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO);
});

test('an order in progress cannot be handed to somebody else', function () {
    // El peor de los casos: el cadete lo está llevando y se lo dan a otro. Quedaba en
    // `con-pedido-app` sin pedido, y la oficina sin saber quién tiene el paquete.
    Queue::fake();

    $llevandolo = unMovilDeLaApp(11, Cadete::ESTADO_CON_PEDIDO_APP);
    $otro = unMovilDeLaApp(22);

    $pedido = unPedidoDadoA($llevandolo);
    $pedido->estado = Pedido::ESTADO_EN_CURSO;
    $pedido->save();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModalDeAsignar([
            'cadete_id' => $otro->id,
        ]))
        ->assertSessionHas('danger');

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_EN_CURSO)
        ->and($pedido->fresh()->cadete_id)->toBe($llevandolo->id);
});

test('a finished order does not go back to assigned', function () {
    // Con un id a mano se le podía dar un cadete a un pedido ya cobrado, que volvía a
    // Asignado: el cadete recibía el aviso de un pedido entregado la semana pasada.
    Queue::fake();

    $cadete = unMovilDeLaApp(11);
    $pedido = Pedido::factory()->create([
        'estado' => Pedido::ESTADO_FINALIZADO,
        'plataforma_origen' => Pedido::PLATAFORMA_WEB,
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
    ]);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModalDeAsignar([
            'cadete_id' => $cadete->id,
        ]))
        ->assertSessionHas('danger');

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_FINALIZADO)
        ->and($pedido->fresh()->cadete_id)->toBeNull();
});

test('the states that can be assigned are the ones the waiting list shows', function () {
    // La pantalla ofrece una lista y la escritura acepta otra es exactamente cómo esto se
    // vuelve a romper: o el operador no puede asignar lo que ve, o puede asignar lo que no.
    Queue::fake();

    $operador = usuarioCon(Rol::EMPLEADO);

    foreach (Pedido::ESTADOS_ESPERANDO_CADETE as $i => $estado) {
        $cadete = unMovilDeLaApp(30 + $i);
        $pedido = Pedido::factory()->create([
            'estado' => $estado,
            'plataforma_origen' => Pedido::PLATAFORMA_WEB,
            'direccion' => 'Balcarce 100',
            'valor' => '1000.00',
        ]);

        $this->actingAs($operador)
            ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModalDeAsignar([
                'cadete_id' => $cadete->id,
            ]));

        expect($pedido->fresh()->cadete_id)->toBe($cadete->id);
    }
});

// --------------------------------------------- 3. aceptar y rechazar del cadete

test('a cadete cannot accept an order that was taken from him', function () {
    $viejo = unMovilDeLaApp(11);
    $nuevo = unMovilDeLaApp(22);

    $pedido = unPedidoDadoA($viejo);

    // Se lo pasan al otro mientras el primero tiene la pantalla abierta.
    $pedido->cadete()->associate($nuevo)->save();

    expect((new PedidoDelCadete)->aceptar($pedido, $viejo))->toBeFalse()
        ->and($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO)
        ->and($pedido->fresh()->cadete_id)->toBe($nuevo->id)
        // Y no se queda creyendo que lo lleva.
        ->and($viejo->fresh()->estado)->toBe(Cadete::ESTADO_ACTIVO_APP);
});

test('a cadete cannot release an order that was taken from him', function () {
    $viejo = unMovilDeLaApp(11);
    $nuevo = unMovilDeLaApp(22);

    $pedido = unPedidoDadoA($viejo);
    $pedido->cadete()->associate($nuevo)->save();

    expect((new PedidoDelCadete)->rechazar($pedido, $viejo))->toBeFalse()
        ->and($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO)
        ->and($pedido->fresh()->cadete_id)->toBe($nuevo->id);
});

// ------------------------------------------------- 4. aceptar es una transacción

test('accepting leaves nothing half written when something fails', function () {
    // ⚠️ Sin transacción quedaba el pedido En curso y el cadete `activo-app`: figurando
    // libre con un pedido encima, que es como la oficina le asigna otro sin saberlo.
    $cadete = unMovilDeLaApp(11);
    $pedido = unPedidoDadoA($cadete);

    Cadete::saving(function (): void {
        throw new RuntimeException('se cayó justo en el medio');
    });

    expect(fn () => (new PedidoDelCadete)->aceptar($pedido, $cadete))
        ->toThrow(RuntimeException::class);

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO)
        ->and($pedido->fresh()->cadete_id)->toBe($cadete->id)
        ->and(LogEstadoPedido::query()->where('pedido_id', $pedido->id)->count())->toBe(0);
});

test('accepting does not tell anybody until it is written', function () {
    // El aviso al cliente y el reloj del aviso de la hora salen del lado del que cambió la
    // fila, y después de que la fila esté escrita: avisarle a un cliente de un pedido que
    // después se deshace es peor que no avisarle.
    Queue::fake();

    $cadete = unMovilDeLaApp(11);
    $pedido = unPedidoDadoA($cadete);

    $nivel = null;
    Cadete::saved(function () use (&$nivel): void {
        $nivel = DB::transactionLevel();
    });

    $base = DB::transactionLevel();

    (new PedidoDelCadete)->aceptar($pedido, $cadete);

    expect($nivel)->toBeGreaterThan($base);
});
