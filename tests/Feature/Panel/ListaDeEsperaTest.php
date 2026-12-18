<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Jobs\CancelarPedidoSinConfirmar;
use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\LogEstadoPedido;
use App\Models\MotivoBloqueo;
use App\Models\MovimientoCobranzaSaldo;
use App\Models\Pedido;
use App\Models\Rol;
use App\Support\MarcaDeImpresion;
use App\Support\Monto;
use Illuminate\Support\Facades\Queue;

/*
| Inicio — tercera parte: la lista de espera y su modal.
|
| Lo que hay que garantizar es que el pedido vaya al estado correcto según dónde está
| trabajando el cadete, que el saldo se controle contra el valor que se está tipeando, y que
| un comercio no pueda asignar nada: en el sistema viejo ese endpoint no preguntaba ni el rol
| ni de quién era el pedido.
*/

function unPedidoEnEspera(string $estado = Pedido::ESTADO_SIN_ASIGNAR, string $plataforma = Pedido::PLATAFORMA_WEB): Pedido
{
    return Pedido::factory()->create([
        'estado' => $estado,
        'plataforma_origen' => $plataforma,
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
    ]);
}

function unCadeteParaAsignar(string $estado, string $modalidad = Cadete::COBRANZA_SEMANAL): Cadete
{
    return Cadete::factory()->create([
        'numero_movil' => 11,
        'estado' => $estado,
        'orden_cola' => 1000,
        'modalidad_cobranza' => $modalidad,
        'cobranza_saldo' => '5000.00',
    ]);
}

/** El porcentaje que se le descuenta al cadete de saldo por cada pedido. */
function elPorcentajeDeCobranza(string $porcentaje): void
{
    Configuracion::query()->updateOrCreate(
        ['nombre' => 'COBRANZA_SALDO_PORCENTAJE'],
        ['titulo' => 'Porcentaje de cobranza', 'tipo' => 'numero', 'valor' => $porcentaje],
    );
}

/** Lo mínimo que el modal manda: el formulario exige dirección y valor. */
function loQueMandaElModal(array $extra = []): array
{
    return array_merge([
        'direccion' => 'Balcarce 100',
        'valor' => '1000.00',
    ], $extra);
}

test('the office sees the waiting list and a shop does not', function () {
    unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina->has('espera', 1)->has('paraAsignar'));

    $this->actingAs(usuarioCon(Rol::RESTRINGIDO, Cliente::factory()->create()))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina
            ->where('espera', null)
            ->where('paraAsignar', null));
});

test('the waiting list is the queue, and the orders screen is not', function () {
    // ⚠️ Hasta el 2026-11-03 las dos pantallas mostraban esto, y era un error: la cola
    // estaba dos veces y el listado general no estaba en ninguna parte. Acá se fija que
    // la cola es de Inicio; que el listado es otra cosa lo fija `PedidosTest`.
    unPedidoEnEspera(Pedido::ESTADO_SIN_ASIGNAR);
    unPedidoEnEspera(Pedido::ESTADO_CANCELADO);
    unPedidoEnEspera(Pedido::ESTADO_ACEPTADO);

    // Éstos no esperan a nadie.
    unPedidoEnEspera(Pedido::ESTADO_EN_CURSO);
    unPedidoEnEspera(Pedido::ESTADO_FINALIZADO);
    unPedidoEnEspera(Pedido::ESTADO_COTIZADO);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(function ($pagina) {
            $estados = array_column($pagina->toArray()['props']['espera'], 'estado');

            expect($estados)->toHaveCount(3)
                // Los resueltos arriba: es el orden del scope.
                ->and($estados[0])->toBe(Pedido::ESTADO_CANCELADO);
        });
});

test('the waiting list carries the row and not the whole order', function () {
    // ⚠️ El teléfono y el detalle salen sólo cuando alguien abre el modal, como la cola de
    // cadetes: es una pantalla que está abierta todo el día en una oficina.
    unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => expect(
            array_keys($pagina->toArray()['props']['espera'][0]),
        )->toBe([
            'id', 'numero', 'numero_corto', 'cliente', 'direccion', 'destino',
            'estado', 'plataforma', 'distintivo',
        ]));
});

test('the row carries who loaded the order, in two letters over their colour', function () {
    // ⚠️ Esto no es decoración: la lista la miran varias personas a la vez y el distintivo es
    // lo que le deja a cada una ver cuáles son sus pedidos sin leer nada.
    $quienCarga = usuarioCon(Rol::EMPLEADO);
    $quienCarga->update(['name' => 'Agustina', 'iniciales' => 'ab', 'color' => '#393ec6']);

    $pedido = unPedidoEnEspera();
    $pedido->user()->associate($quienCarga)->save();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina
            ->where('espera.0.distintivo.iniciales', 'ab')
            ->where('espera.0.distintivo.color', '#393ec6')
            ->where('espera.0.distintivo.nombre', 'Agustina')
            // El color del texto lo decide el servidor, por la luminancia del fondo.
            ->has('espera.0.distintivo.contraste'));
});

test('without initials or without colour there is no badge to draw', function () {
    // ⚠️ Hacen falta las dos cosas, como el `@if` del panel viejo: unas iniciales sin color no
    // se distinguen de las de al lado, que es justo para lo que sirven. Medido sobre la base
    // de desarrollo: 35 cuentas tienen iniciales y 32 tienen color.
    $sinColor = usuarioCon(Rol::EMPLEADO);
    $sinColor->update(['iniciales' => 'xy', 'color' => null]);

    $conColor = usuarioCon(Rol::EMPLEADO);
    $conColor->update(['iniciales' => null, 'color' => '#ff0000']);

    foreach ([$sinColor, $conColor] as $usuario) {
        $pedido = unPedidoEnEspera();
        $pedido->user()->associate($usuario)->save();
    }

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(function ($pagina) {
            foreach ($pagina->toArray()['props']['espera'] as $fila) {
                expect($fila['distintivo'])->toBeNull();
            }
        });
});

test('the modal header says who loaded it, with the same badge as the row', function () {
    // La cabecera del modal y la fila tienen que decir lo mismo: es la misma función.
    $quienCarga = usuarioCon(Rol::EMPLEADO);
    $quienCarga->update(['name' => 'Agustina', 'iniciales' => 'ab', 'color' => '#393ec6']);

    $pedido = unPedidoEnEspera();
    $pedido->user()->associate($quienCarga)->save();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->getJson("/panel/pedidos/{$pedido->id}/detalle")
        ->assertJsonPath('cargado_por', 'Agustina')
        ->assertJsonPath('distintivo.iniciales', 'ab')
        ->assertJsonPath('distintivo.color', '#393ec6');
});

test('an order nobody signed carries no badge, and does not pretend otherwise', function () {
    // ⚠️ Pasa de verdad: 12 de los 903.489 pedidos de la base de desarrollo no tienen quién
    // los cargó, y son justamente los que quedaron en la lista de espera.
    $pedido = unPedidoEnEspera();
    $pedido->user()->dissociate()->save();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina->where('espera.0.distintivo', null));

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->getJson("/panel/pedidos/{$pedido->id}/detalle")
        ->assertJsonPath('cargado_por', null)
        ->assertJsonPath('distintivo', null);
});

test('the queue goes first in its order, and the ones with an order underneath', function () {
    // ⚠️ **Arriba el orden es la regla de la casa**: el pedido le toca al que esperó más,
    // así que ese grupo sale por `orden_cola` y no por móvil. El panel viejo hacía otra cosa
    // y se contradecía solo: el primer dibujado traía los 134 cadetes no bloqueados y cinco
    // segundos después `recargarCadetesActivos()` lo reemplazaba por `Cadete::all()` —220,
    // con los 86 que tienen el usuario bloqueado adentro—.
    //
    // ⚠️ **Y abajo van los que ya tienen pedido en la mano, que no es una excepción sino
    // cómo se trabaja**: se le dan dos o tres seguidos para la misma zona y al aceptar el
    // primero sale de la cola. Lo que no se ofrece es el resto del padrón.
    unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);

    // Entró antes a la cola: va primero, aunque su móvil sea más alto.
    $temprano = Cadete::factory()->create([
        'numero_movil' => 99,
        'estado' => Cadete::ESTADO_ACTIVO_APP,
        'orden_cola' => 500,
    ]);

    // Esperando, pero con un pedido recién asignado que todavía no aceptó: sigue arriba
    // —es donde la oficina lo busca— y la lista dice que tiene uno encima.
    Pedido::factory()->enEstado(Pedido::ESTADO_ASIGNADO)->create(['cadete_id' => $temprano->id]);

    // Inactivo y sin nada en la mano: no se ofrece.
    Cadete::factory()->create(['numero_movil' => 22, 'estado' => Cadete::ESTADO_INACTIVO]);

    // Con dos pedidos encima: abajo, y con la cuenta, que es lo que decide si se le carga
    // otro.
    $entregando = Cadete::factory()->create([
        'numero_movil' => 33,
        'estado' => Cadete::ESTADO_CON_PEDIDO_APP,
        'orden_cola' => 1,
    ]);
    Pedido::factory()->enEstado(Pedido::ESTADO_EN_CURSO)->create(['cadete_id' => $entregando->id]);
    Pedido::factory()->enEstado(Pedido::ESTADO_ASIGNADO)->create(['cadete_id' => $entregando->id]);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(function ($pagina) {
            $ofrecidos = $pagina->toArray()['props']['paraAsignar'];

            expect(array_column($ofrecidos, 'movil'))->toBe([99, 11, 33])
                ->and(array_column($ofrecidos, 'en_la_cola'))->toBe([true, true, false])
                ->and(array_column($ofrecidos, 'pendientes'))->toBe([1, 0, 2])
                // Cinco valores por cadete: ni el DNI, ni el teléfono, ni la dirección.
                ->and(array_keys($ofrecidos[0]))
                ->toBe(['id', 'movil', 'nombre', 'en_la_app', 'en_la_cola', 'pendientes']);
        });
});

test('a blocked cadete is not offered, not even from the queue', function () {
    // ⚠️ **Bloquear no saca de la cola**: `IngresoALaCola` sólo niega la ENTRADA, así que
    // al que lo bloquean mientras espera se queda ahí adentro. Es el agujero por el que el
    // selector viejo dejaba darle un pedido a una cuenta bloqueada —los 86—.
    $bloqueado = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);
    $bloqueado->user->bloqueado = MotivoBloqueo::FALTA_DE_PAGO;
    $bloqueado->user->save();

    // El único que queda: en la cola y con la cuenta habilitada.
    $ofrecible = Cadete::factory()->create([
        'numero_movil' => 55,
        'estado' => Cadete::ESTADO_ACTIVO_APP,
        'orden_cola' => 900,
    ]);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina
            ->has('paraAsignar', 1)
            ->where('paraAsignar.0.id', $ofrecible->id)
            // En la cola de la pantalla el bloqueado sigue estando: ese es el estado real,
            // y la oficina tiene que verlo para sacarlo.
            ->has('cola', 2)
            ->etc());
});

test('the one who left the queue in the middle can still be given the order', function () {
    // ⚠️ **Lo que se recortó es lo que se OFRECE, no lo que el servidor acepta**, y es a
    // propósito: entre que la pantalla se dibuja y el operador aprieta Asignar, el cadete
    // elegido puede haberse ido de la cola —se la quitó él mismo desde la app—, y eso no
    // tiene que convertirse en un error con el modal lleno de datos. Es también la rama
    // `default` del switch viejo: queda Finalizado y no se le cobra.
    $pedido = unPedidoEnEspera();
    $afuera = Cadete::factory()->create([
        'numero_movil' => 77,
        'apellidos' => 'Quiroga',
        'estado' => Cadete::ESTADO_INACTIVO,
    ]);

    $empleado = usuarioCon(Rol::EMPLEADO);

    // No se ofrece: no está en la lista de espera y no le quedó nada en la mano.
    $this->actingAs($empleado)
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina->has('paraAsignar', 0)->etc());

    // Y si llega igual, se asigna.
    $this->actingAs($empleado)
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $afuera->id,
        ]))
        ->assertRedirect();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_FINALIZADO)
        ->and($pedido->fresh()->cadete_id)->toBe($afuera->id)
        // No pasó por el mostrador, así que no sale de ninguna cola ni se le cobra.
        ->and($afuera->fresh()->estado)->toBe(Cadete::ESTADO_INACTIVO);
});

test('an amount that does not fit the column is refused, not a 500', function (string $campo) {
    // ⚠️ El tope estaba escrito a mano —`max:9999999999.99`— y ahora sale de la columna.
    // Esto comprueba que el cambio no aflojó el techo. Ver `App\Support\Monto`.
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->from('/panel')
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            $campo => bcadd(Monto::maximo(), '0.01', 2),
        ]))
        ->assertSessionHasErrors($campo);

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_SIN_ASIGNAR);
})->with(['valor', 'garantia']);

test('a cadete taken from the counter finishes the order and leaves the queue', function () {
    // ⚠️ `activo-web` quiere decir que está en el mostrador: se lleva el pedido en la mano,
    // así que el pedido queda Finalizado y el cadete sale de la cola. No hay app que confirme.
    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]))
        ->assertRedirect()
        ->assertSessionHas('success');

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_FINALIZADO)
        ->and($pedido->fresh()->cadete_id)->toBe($cadete->id)
        ->and($cadete->fresh()->estado)->toBe(Cadete::ESTADO_INACTIVO);
});

test('a cadete working from the app gets five minutes to confirm', function () {
    Queue::fake();

    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_APP);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]));

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ASIGNADO)
        // El de la app sigue en la cola: el estado lo cambia él desde el teléfono.
        ->and($cadete->fresh()->estado)->toBe(Cadete::ESTADO_ACTIVO_APP);

    Queue::assertPushed(CancelarPedidoSinConfirmar::class);
});

test('the clock cancels an order that was never confirmed, and leaves the rest alone', function () {
    $sinConfirmar = unPedidoEnEspera(Pedido::ESTADO_ASIGNADO);
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_APP);
    $sinConfirmar->cadete()->associate($cadete)->save();

    (new CancelarPedidoSinConfirmar($sinConfirmar, $cadete->id))->handle();

    expect($sinConfirmar->fresh()->estado)->toBe(Pedido::ESTADO_CANCELADO)
        ->and($sinConfirmar->fresh()->cadete_id)->toBeNull();

    // ⚠️ El que el cadete sí aceptó no se toca. El trabajo se ejecuta igual —no hay forma de
    // desencolarlo— y esa comprobación es lo que lo hace inofensivo.
    $aceptado = unPedidoEnEspera(Pedido::ESTADO_EN_CURSO);
    $aceptado->cadete()->associate($cadete)->save();

    (new CancelarPedidoSinConfirmar($aceptado, $cadete->id))->handle();

    expect($aceptado->fresh()->estado)->toBe(Pedido::ESTADO_EN_CURSO)
        ->and($aceptado->fresh()->cadete_id)->toBe($cadete->id);
});

test('the cadete who paid by balance is charged, and only once', function () {
    elPorcentajeDeCobranza('10');

    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB, Cadete::COBRANZA_SALDO);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
            'valor' => '2000.00',
        ]));

    // El 10% de los 2.000 que se acaban de tipear, no de los 1.000 guardados.
    expect($cadete->fresh()->cobranza_saldo)->toBe('4800.00');

    $movimiento = MovimientoCobranzaSaldo::query()->where('pedido_id', $pedido->id)->first();

    expect($movimiento)->not->toBeNull()
        ->and($movimiento->monto)->toBe('200.00')
        // ⚠️ PANEL-13: quién lo hizo se escribe siempre.
        ->and($movimiento->user_id)->not->toBeNull();
});

test('a cadete without enough balance is refused, and told how much is missing', function () {
    // ⚠️ El sistema viejo contestaba «Cadete con saldo insuficiente.» y había que ir a otra
    // pantalla a ver de cuánto estamos hablando.
    elPorcentajeDeCobranza('10');

    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB, Cadete::COBRANZA_SALDO);
    $cadete->update(['cobranza_saldo' => '50.00']);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
            'valor' => '2000.00',
        ]))
        ->assertSessionHasErrors('cadete_id');

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_SIN_ASIGNAR)
        ->and($pedido->fresh()->cadete_id)->toBeNull()
        ->and($cadete->fresh()->cobranza_saldo)->toBe('50.00');
});

test('the balance is measured against the price being typed, not the saved one', function () {
    // El control viejo ya hacía esto y es lo que hay que conservar: el pedido vale 1.000
    // guardado, se tipea 20.000, y el saldo alcanza para el primero pero no para el segundo.
    elPorcentajeDeCobranza('10');

    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB, Cadete::COBRANZA_SALDO);
    $cadete->update(['cobranza_saldo' => '150.00']);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
            'valor' => '20000.00',
        ]))
        ->assertSessionHasErrors('cadete_id');
});

test('a cadete who pays weekly is never stopped by the balance', function () {
    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB, Cadete::COBRANZA_SEMANAL);
    $cadete->update(['cobranza_saldo' => '0.00']);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]))
        ->assertSessionHasNoErrors();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_FINALIZADO)
        ->and($cadete->fresh()->cobranza_saldo)->toBe('0.00');
});

test('the fields the modal edits are saved, and nothing else is', function () {
    // ⚠️ En el sistema viejo esto era `update($request->all())` sobre un $fillable que
    // incluye `estado`, `plataforma_origen`, `user_id` y `cliente_id`.
    $pedido = unPedidoEnEspera();
    $otroCliente = Cliente::factory()->create();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'direccion' => 'Muñecas 500',
            'destino' => 'San Martín 200',
            'responsable' => 'Quien recibe',
            'telefono' => '3815551234',
            'detalle' => 'Dos cajas',
            'retorno_origen' => '1',
            'garantia' => '300.50',
            // Lo que no se puede tocar desde acá.
            'estado' => Pedido::ESTADO_FINALIZADO,
            'cliente_id' => $otroCliente->id,
            'plataforma_origen' => Pedido::PLATAFORMA_API,
        ]));

    $guardado = $pedido->fresh();

    expect($guardado->direccion)->toBe('Muñecas 500')
        ->and($guardado->destino)->toBe('San Martín 200')
        ->and($guardado->responsable)->toBe('Quien recibe')
        ->and($guardado->telefono)->toBe('3815551234')
        ->and($guardado->detalle)->toBe('Dos cajas')
        ->and($guardado->retorno_origen)->toBeTrue()
        ->and($guardado->garantia)->toBe('300.50')
        // Sin cadete el estado no se toca, y lo que vino de más se descartó.
        ->and($guardado->estado)->toBe(Pedido::ESTADO_SIN_ASIGNAR)
        ->and($guardado->cliente_id)->not->toBe($otroCliente->id)
        ->and($guardado->plataforma_origen)->toBe(Pedido::PLATAFORMA_WEB);
});

test('an order from the api is editable, and that was a hole', function () {
    // ⚠️ Allá la edición corría sólo para `web`, así que en un pedido de la API todo lo que
    // el operador escribía se descartaba en silencio: se podía tipear el precio, apretar
    // Asignar, y el pedido quedaba asignado y sin valor. Es el camino de respaldo del alta
    // por API, cuando el mapa no responde y lo cotiza una persona.
    $pedido = unPedidoEnEspera(Pedido::ESTADO_SIN_ASIGNAR, Pedido::PLATAFORMA_API);
    $pedido->update(['valor' => null]);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'valor' => '3500.00',
            'direccion' => 'Corrientes 44',
        ]));

    expect($pedido->fresh()->valor)->toBe('3500.00')
        ->and($pedido->fresh()->direccion)->toBe('Corrientes 44');
});

test('an order from the app keeps its fields and gets quoted when the price changes', function () {
    $pedido = unPedidoEnEspera(Pedido::ESTADO_SIN_ASIGNAR, Pedido::PLATAFORMA_APP);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'direccion' => 'Esto no se guarda',
            'valor' => '4000.00',
        ]));

    $guardado = $pedido->fresh();

    expect($guardado->direccion)->toBe('Balcarce 100')
        ->and($guardado->valor)->toBe('4000.00')
        ->and($guardado->estado)->toBe(Pedido::ESTADO_COTIZADO);
});

test('an order from the app with the same price is not quoted again', function () {
    // ⚠️ `bccomp` y no `!=`: «1000.00» y «1000» son el mismo precio.
    $pedido = unPedidoEnEspera(Pedido::ESTADO_SIN_ASIGNAR, Pedido::PLATAFORMA_APP);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'valor' => '1000',
        ]));

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_SIN_ASIGNAR);
});

test('every assignment leaves a line in the history', function () {
    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]));

    $log = LogEstadoPedido::query()->where('pedido_id', $pedido->id)->latest('id')->first();

    expect($log)->not->toBeNull()
        ->and($log->estado)->toBe(Pedido::ESTADO_FINALIZADO)
        ->and($log->plataforma_origen)->toBe(LogEstadoPedido::WEB)
        ->and($log->user_id)->not->toBeNull();
});

test('an order without an address or a price is refused', function () {
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", ['direccion' => '', 'valor' => ''])
        ->assertSessionHasErrors(['direccion', 'valor']);
});

test('a shop cannot assign a cadete, not even to its own order', function () {
    // El mismo recorte que el sistema viejo: `ajax/pedidos/actualizar` vive en el grupo
    // `rol:empleado,admin` y la lista de espera entera está dentro de un `@if` de oficina.
    // Que sea su propio pedido no cambia nada: asignar cadetes no es algo que haga un
    // comercio.
    $comercio = Cliente::factory()->create();
    $pedido = unPedidoEnEspera();
    $pedido->update(['cliente_id' => $comercio->id]);
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);

    $this->actingAs(usuarioCon(Rol::RESTRINGIDO, $comercio))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]))
        ->assertForbidden();

    expect($pedido->fresh()->cadete_id)->toBeNull();
});

test('deleting an order from the modal is a soft delete', function () {
    // ⚠️ Borrado lógico, como el sistema viejo: así es como la oficina se deshace de los
    // pedidos que no llegan al final.
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->delete("/panel/pedidos/{$pedido->id}")
        ->assertRedirect()
        ->assertSessionHas('success');

    expect(Pedido::query()->find($pedido->id))->toBeNull()
        ->and(Pedido::withTrashed()->find($pedido->id))->not->toBeNull();
});

test('a shop cannot delete somebody else order', function () {
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::RESTRINGIDO, Cliente::factory()->create()))
        ->delete("/panel/pedidos/{$pedido->id}")
        // 404 y no 403: un comercio puede probar ids, y un 403 le confirma que existe.
        ->assertNotFound();

    expect(Pedido::query()->find($pedido->id))->not->toBeNull();
});

test('the detail of an order comes as json, with what the modal draws', function () {
    $pedido = unPedidoEnEspera();
    $pedido->update(['telefono' => '3815550000', 'responsable' => 'Quien recibe']);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->getJson("/panel/pedidos/{$pedido->id}/detalle")
        ->assertSuccessful()
        ->assertJsonPath('id', $pedido->id)
        ->assertJsonPath('telefono', '3815550000')
        ->assertJsonPath('responsable', 'Quien recibe')
        // Los de la web se editan; los de la app no.
        ->assertJsonPath('editable', true);

    $deLaApp = unPedidoEnEspera(Pedido::ESTADO_SIN_ASIGNAR, Pedido::PLATAFORMA_APP);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->getJson("/panel/pedidos/{$deLaApp->id}/detalle")
        ->assertJsonPath('editable', false);
});

test('a shop cannot ask for the detail of an order, not even its own', function () {
    // ⚠️ 403 y no 404: acá no niega la policy sino el middleware de rol, que contesta antes
    // de mirar qué pedido es, así que no dice nada sobre si existe. Es el mismo recorte del
    // sistema viejo, donde `ajax/pedidos/getById` vive en el grupo `rol:empleado,admin`.
    $comercio = Cliente::factory()->create();
    $ajeno = unPedidoEnEspera();
    $propio = unPedidoEnEspera();
    $propio->update(['cliente_id' => $comercio->id]);

    foreach ([$ajeno, $propio] as $pedido) {
        $this->actingAs(usuarioCon(Rol::RESTRINGIDO, $comercio))
            ->getJson("/panel/pedidos/{$pedido->id}/detalle")
            ->assertForbidden();
    }
});

test('the waiting list is filtered by reach, and that changes nothing for the office', function () {
    // ⚠️ **Esto es lo que hay que no romper.** El panel viejo arma esta columna con
    // `Pedido::getSinCadete()`, que NO filtra por cliente, y se la muestra sólo a la oficina.
    // Acá la consulta pasa por `alcanzablesPor` —en este sistema los listados de pedidos
    // filtran en la consulta y no con la policy, porque una policy responde por una fila, ver
    // SEC-7—, y ese scope filtra únicamente al rol `restringido`. O sea que para admin y
    // empleado tiene que dar exactamente lo mismo que no filtrar.
    //
    // Se comparan los ids y no las cantidades: dos cantidades pueden coincidir por casualidad.
    // Medido además contra la base de desarrollo: los mismos 5 pedidos con el scope y sin él.
    $deUnComercio = Cliente::factory()->create();
    $deOtro = Cliente::factory()->create();

    unPedidoEnEspera()->update(['cliente_id' => $deUnComercio->id]);
    unPedidoEnEspera()->update(['cliente_id' => $deOtro->id]);
    unPedidoEnEspera()->update(['cliente_id' => null]);

    $sinFiltrar = Pedido::query()->esperandoCadete()->pluck('id')->all();

    expect($sinFiltrar)->toHaveCount(3);

    foreach ([Rol::ADMIN, Rol::EMPLEADO] as $rol) {
        $this->actingAs(usuarioCon($rol))
            ->get('/panel')
            ->assertInertia(fn ($pagina) => expect(
                array_column($pagina->toArray()['props']['espera'], 'id'),
            )->toBe($sinFiltrar, "el rol {$rol} ve otra cosa"));
    }
});

test('showing the waiting list is a rule about orders, not about cadetes', function () {
    // ⚠️ La primera versión dibujaba esta columna cuando el usuario podía ver CADETES, que da
    // la misma respuesta por el motivo equivocado: el día que cambie quién puede ver cadetes
    // cambiaría también quién ve los pedidos de la oficina, sin que nadie lo decida.
    foreach ([Rol::ADMIN, Rol::EMPLEADO] as $rol) {
        expect(usuarioCon($rol)->can('verListaDeEspera', Pedido::class))->toBeTrue();
    }

    expect(usuarioCon(Rol::RESTRINGIDO, Cliente::factory()->create())
        ->can('verListaDeEspera', Pedido::class))->toBeFalse();
});

/*
| La tilde de «Imprimir pedido», que no tiene equivalente en el sistema viejo.
|
| Lo que hay que garantizar es que la marca sobreviva a que el cadete aparezca más tarde
| —que es para lo único que se la guarda— y que se vaya sola cuando ya cumplió. Lo que
| imprime es el navegador; acá se prueba la nota que le queda al servidor.
*/

test('the print mark is remembered, and travels with the order detail', function () {
    // ⚠️ El caso que importa: se marca ahora y el cadete aparece dentro de dos horas,
    // quizá puesto por otra persona. Si la marca viviera en el navegador que la puso, en
    // ese caso —el único para el que se la guarda— se habría perdido.
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->getJson("/panel/pedidos/{$pedido->id}/detalle")
        ->assertJsonPath('imprimir', false);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->put("/panel/pedidos/{$pedido->id}/impresion", ['imprimir' => true])
        ->assertSessionHasNoErrors();

    expect(MarcaDeImpresion::puesta($pedido))->toBeTrue();

    // Otra persona, otra sesión: la ve igual.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->getJson("/panel/pedidos/{$pedido->id}/detalle")
        ->assertJsonPath('imprimir', true);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->put("/panel/pedidos/{$pedido->id}/impresion", ['imprimir' => false]);

    expect(MarcaDeImpresion::puesta($pedido))->toBeFalse();
});

test('the mark waits for the cadete, and is dropped once there is one', function () {
    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);

    MarcaDeImpresion::poner($pedido, true);

    // Guardar sin cadete no es asignar: el pedido sigue esperando y la marca con él.
    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal());

    expect(MarcaDeImpresion::puesta($pedido))->toBeTrue();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]))
        ->assertSessionHasNoErrors();

    // Ya hay a quién darle el papel: la marca cumplió. Si se quedara, el pedido volvería a
    // salir impreso la próxima vez que alguien lo abra y lo guarde.
    expect($pedido->fresh()->cadete_id)->toBe($cadete->id)
        ->and(MarcaDeImpresion::puesta($pedido))->toBeFalse();
});

test('marking an order for printing is for whoever can assign it', function () {
    // El mismo permiso que asignar: la marca dice qué va a pasar cuando se lo asignen.
    $comercio = Cliente::factory()->create();
    $pedido = unPedidoEnEspera();
    $pedido->update(['cliente_id' => $comercio->id]);

    $this->actingAs(usuarioCon(Rol::RESTRINGIDO, $comercio))
        ->put("/panel/pedidos/{$pedido->id}/impresion", ['imprimir' => true])
        ->assertForbidden();

    expect(MarcaDeImpresion::puesta($pedido))->toBeFalse();
});

test('the mark is a yes or a no, and nothing else', function () {
    $pedido = unPedidoEnEspera();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->put("/panel/pedidos/{$pedido->id}/impresion", ['imprimir' => 'cuando pueda'])
        ->assertSessionHasErrors('imprimir');

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->put("/panel/pedidos/{$pedido->id}/impresion", [])
        ->assertSessionHasErrors('imprimir');

    expect(MarcaDeImpresion::puesta($pedido))->toBeFalse();
});

test('the message of an assignment is said once, and not at every refresh', function () {
    // ⚠️ **Esto salía mal y se veía:** después de asignar, el cartel «Pedido … asignado al
    // móvil …» volvía a aparecer cada pocos segundos, uno atrás del otro, hasta que alguien
    // cambiaba de pantalla.
    //
    // Inicio se refresca solo con `usePoll(..., { only: [...] })`, y en una recarga parcial
    // Inertia manda SÓLO las props pedidas y deja las demás como estaban. El aviso no
    // estaba entre las pedidas, así que el mensaje quedaba pegado en las props de la página
    // y el front —que escucha cada visita— lo volvía a cantar en cada refresco.
    //
    // Lo que fija este test es que el aviso viaje también en las parciales: vacío, que es
    // lo que un mensaje de sesión vale después de haberse leído una vez.
    $pedido = unPedidoEnEspera();
    $cadete = unCadeteParaAsignar(Cadete::ESTADO_ACTIVO_WEB);
    $empleado = usuarioCon(Rol::EMPLEADO);

    $this->actingAs($empleado)
        ->patch("/panel/pedidos/{$pedido->id}/asignacion", loQueMandaElModal([
            'cadete_id' => $cadete->id,
        ]));

    // La visita que sigue al redirect: acá sale el cartel, una vez.
    $this->actingAs($empleado)
        ->get('/panel')
        ->assertInertia(fn ($pagina) => $pagina->where(
            'aviso.success',
            "Pedido {$pedido->numero} asignado al móvil {$cadete->numero_movil}.",
        ));

    // Y el refresco, que pide cuatro props: el aviso tiene que venir igual —si no, el de
    // antes sigue en la página— y tiene que venir vacío.
    $this->actingAs($empleado)
        ->get('/panel', [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'inicio/index',
            'X-Inertia-Partial-Data' => 'cola,porQueNoLimpiar,espera,paraAsignar',
            // Sin la version, Inertia contesta 409 y manda a recargar la pagina entera.
            // La calcula el middleware a partir del manifiesto de Vite, como en un
            // refresco de verdad.
            'X-Inertia-Version' => (string) (new HandleInertiaRequests)->version(request()),
        ])
        ->assertOk()
        // ⚠️ A mano y no con `assertInertia`: ese ayudante lee la vista, y una recarga
        // parcial no tiene vista, contesta el JSON de la página.
        ->assertJsonStructure(['props' => ['aviso' => ['success', 'danger']]])
        ->assertJsonPath('props.aviso.success', null)
        ->assertJsonPath('props.aviso.danger', null);
});
