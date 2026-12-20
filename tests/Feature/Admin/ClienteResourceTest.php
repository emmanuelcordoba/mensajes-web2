<?php

use App\Filament\Resources\Clientes\Pages\CreateCliente;
use App\Filament\Resources\Clientes\Pages\EditCliente;
use App\Filament\Resources\Clientes\Pages\ListClientes;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\BajaDeCliente;
use App\Services\BorradoDefinitivoDeCliente;
use Livewire\Livewire;

/*
| La pantalla de clientes de /admin.
|
| Lo que más vale acá es la baja. Dar de baja un cliente no es borrar una fila: se lleva
| puestos sus pedidos y su cuenta de la app, y hay un caso en que no se puede hacer.
*/

beforeEach(function () {
    $this->actingAs(usuarioCon(Rol::ADMIN));
});

test('the push token of a client is never on the screen', function () {
    // ⚠️ El `--generate` lo pone, porque es una columna más. Con ese token se le mandan
    // notificaciones al teléfono de esa persona.
    Livewire::test(CreateCliente::class)
        ->assertFormFieldDoesNotExist('fcm_token');
});

test('the number is assigned by the database, not typed in', function () {
    // ⚠️ El panel viejo dejaba escribirlo. Acá sale de `clientes_numero_seq`: si se
    // escribe a mano la secuencia no avanza, y el choque aparece después, en el alta de
    // OTRO cliente, que es donde nadie lo va a entender.
    Livewire::test(CreateCliente::class)
        ->assertFormFieldDoesNotExist('numero')
        ->fillForm([
            'nombre' => 'Kiosco de la esquina',
            'direccion' => 'San Martín 1200',
            'telefono' => '3814643232',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Cliente::query()->where('nombre', 'Kiosco de la esquina')->sole()->numero)
        ->toBeGreaterThan(0);
});

test('the number can be corrected when editing, but not onto one already taken', function () {
    $otro = Cliente::factory()->create();
    $cliente = Cliente::factory()->create();

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->fillForm(['numero' => $otro->numero])
        ->call('save')
        ->assertHasFormErrors(['numero']);
});

test('a number taken by a client that was given up stays taken', function () {
    // ⚠️ Mismo caso que con los emails: `clientes.numero` es UNIQUE a secas, así que un
    // cliente dado de baja sigue ocupando su número.
    $baja = Cliente::factory()->create();
    $numero = $baja->numero;
    $baja->delete();

    $cliente = Cliente::factory()->create();

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->fillForm(['numero' => $numero])
        ->call('save')
        ->assertHasFormErrors(['numero']);
});

test('the name the system reads is the one the panel writes', function () {
    // `nombre_mostrado` lo calcula PostgreSQL: gana `nombre`, y si está vacío usa
    // nombres y apellidos. No se escribe desde el formulario.
    $cliente = Cliente::factory()->create([
        'nombre' => null,
        'nombres' => 'Ana',
        'apellidos' => 'Pérez',
    ]);

    expect($cliente->refresh()->nombre_mostrado)->toBe('Ana Pérez');

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->fillForm(['nombre' => 'Farmacia del Pueblo'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cliente->refresh()->nombre_mostrado)->toBe('Farmacia del Pueblo');
});

test('giving up a client takes its orders and its app account with it', function () {
    $cuenta = User::factory()->create();
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    $pedidos = Pedido::factory()->count(3)->create(['cliente_id' => $cliente->id]);

    $llevo = (new BajaDeCliente)->dar($cliente);

    expect($llevo['pedidos'])->toBe(3)
        ->and($llevo['cuenta'])->toBe($cuenta->email)
        ->and($cliente->refresh()->trashed())->toBeTrue()
        ->and($cuenta->refresh()->trashed())->toBeTrue()
        ->and(Pedido::query()->whereIn('id', $pedidos->modelKeys())->count())->toBe(0);
});

test('a client assigned to a panel account cannot be given up', function () {
    // ⚠️ PANEL-6. La cuenta `restringido` que lo tiene asignado NO es la cuenta del
    // cliente: es otra distinta. Si el cliente se va por debajo, esa cuenta entra al
    // panel, ve los campos vacíos y en sólo lectura, y nada le explica por qué.
    $comercio = Cliente::factory()->create();
    usuarioCon(Rol::RESTRINGIDO, $comercio);

    expect(BajaDeCliente::porQueNo($comercio))->toContain('cuenta de panel');

    expect(fn () => (new BajaDeCliente)->dar($comercio))
        ->toThrow(RuntimeException::class);

    expect($comercio->refresh()->trashed())->toBeFalse();
});

test('and neither can the client an integration bills to', function () {
    /*
    | ⚠️ **Es la protección que API 5/7 se trajo gratis por reusar la columna**, y es el
    | argumento más fuerte que tuvo esa decisión: `porQueNo()` pregunta por la columna y no
    | por el rol, así que atar la integración al mismo vínculo que usa `restringido` la cubre
    | sin escribir una línea.
    |
    | Y hace falta: sin esto, dar de baja el cliente del tercero lo deja **cargando pedidos
    | por la API contra una fila borrada**, sin que nada falle y sin que nadie se entere hasta
    | que alguien busque esos pedidos en un reporte.
    */
    $cliente = Cliente::factory()->create();
    usuarioCon(Rol::CLIENTE_API, $cliente);

    expect(BajaDeCliente::porQueNo($cliente))->toContain('cuenta de panel');

    expect(fn () => (new BajaDeCliente)->dar($cliente))
        ->toThrow(RuntimeException::class);

    expect($cliente->refresh()->trashed())->toBeFalse();
});

test('the listing and the rule agree on whether a client can be given up', function () {
    // Una regla, dos lectores: el botón pregunta lo mismo que el servicio aplica. El que
    // se desincroniza en silencio es el listado, que ofrece algo que después falla.
    $sePuede = Cliente::factory()->create();
    $noSePuede = Cliente::factory()->create();
    usuarioCon(Rol::RESTRINGIDO, $noSePuede);

    Livewire::test(ListClientes::class)
        ->callTableAction('baja', $noSePuede)
        ->assertNotified();

    expect($noSePuede->refresh()->trashed())->toBeFalse();

    Livewire::test(ListClientes::class)
        ->callTableAction('baja', $sePuede);

    expect($sePuede->refresh()->trashed())->toBeTrue();
});

test('the origin filter separates the app from the office', function () {
    $deLaApp = Cliente::factory()->create(['plataforma' => Cliente::PLATAFORMA_APP]);
    $delPanel = Cliente::factory()->create(['plataforma' => null]);

    Livewire::test(ListClientes::class)
        ->filterTable('plataforma', Cliente::PLATAFORMA_APP)
        ->assertCanSeeTableRecords([$deLaApp])
        ->assertCanNotSeeTableRecords([$delPanel])
        ->filterTable('plataforma', 'panel')
        ->assertCanSeeTableRecords([$delPanel])
        ->assertCanNotSeeTableRecords([$deLaApp]);
});

/*
| El borrado de los datos, que es lo que estaba roto.
|
| El botón ya existía: `EditCliente` ofrecía un `ForceDeleteAction` pelado de Filament.
| No estaba bloqueado, estaba HABILITADO, porque `ClientePolicy` no tenía método
| `forceDelete()` y Filament habilita la acción cuando el método falta. Sobre un cliente
| con pedidos devolvía un 500; sobre uno sin pedidos borraba sin dejar registro.
|
| Y después cambió lo que el botón hace: un cliente con pedidos ya no se niega, se
| desvía. Estos tests fijan los dos finales y el único freno que queda.
*/

test('un cliente que no arrastra nada pierde la fila desde la pantalla', function () {
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $id = $cliente->id;
    $cliente->delete();

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->assertActionEnabled('forceDelete')
        ->callAction('forceDelete');

    expect(Cliente::withTrashed()->find($id))->toBeNull();
});

test('⚠️ un cliente con pedidos también se puede borrar, y conserva la fila', function () {
    /*
    | Éste es el caso que antes daba 500 y después quedó negado. Ahora el botón se ofrece
    | habilitado y lo que hace es vaciar la fila: el pedido sigue estando, con su cadete
    | y su valor, y sin el nombre ni el teléfono de la persona.
    */
    $cliente = Cliente::factory()->create(['user_id' => null, 'telefono' => '3514445566']);
    $pedido = Pedido::factory()->create([
        'cliente_id' => $cliente->id,
        'telefono' => '3514445566',
        'direccion' => 'San Martín 450',
    ]);
    $cliente->delete();

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->assertActionEnabled('forceDelete')
        ->callAction('forceDelete');

    $quedo = Cliente::withTrashed()->find($cliente->id);

    expect($quedo)->not->toBeNull()
        ->and($quedo->nombre_mostrado)->toBe(BorradoDefinitivoDeCliente::NOMBRE)
        ->and($pedido->fresh()->telefono)->toBeNull()
        ->and($pedido->fresh()->direccion)->toBe('San Martín 450');
});

test('⚠️ el botón está deshabilitado mientras una cuenta de panel lo tenga asignado', function () {
    // El único freno que queda, y no es historia: es un permiso vigente. El botón se
    // muestra deshabilitado y con el motivo, no escondido: que desaparezca haría que
    // alguien lo intente de nuevo mañana.
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $cliente->delete();
    usuarioCon(Rol::EMPLEADO)->update(['cliente_asignado_id' => $cliente->id]);

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->assertActionVisible('forceDelete')
        ->assertActionDisabled('forceDelete');
});

test('⚠️ forzar la llamada sobre un cliente frenado no borra nada', function () {
    /*
    | El 500 salía de acá: la acción pelada dejaba subir la excepción de la clave foránea
    | hasta el navegador. Ahora la autorización corta antes, y la llamada no llega al
    | borrado.
    |
    | ⚠️ Y no se envía ningún aviso, a propósito: Filament ni siquiera ejecuta la acción,
    | así que el `try` de `BorrarClienteDefinitivamente` no se alcanza por este camino.
    | Ese `try` cubre otra cosa —que la regla cambie entre que se dibujó la pantalla y se
    | apretó el botón—, y eso lo fija el test del servicio que llama a `ejecutar()` directo.
    */
    $cliente = Cliente::factory()->create(['user_id' => null, 'nombre' => 'Panadería La Esquina']);
    $cliente->delete();
    usuarioCon(Rol::EMPLEADO)->update(['cliente_asignado_id' => $cliente->id]);

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->callAction('forceDelete');

    expect(Cliente::withTrashed()->find($cliente->id)->nombre)->toBe('Panadería La Esquina');
});

test('an employee cannot force delete a client', function () {
    // El mismo recorte que la baja: `clientes.destroy` suma `rol:admin` encima. Ver SEC-4.
    $this->actingAs(usuarioCon(Rol::EMPLEADO));

    $cliente = Cliente::factory()->create();
    $cliente->delete();

    Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->assertActionDisabled('forceDelete');
});

test('⚠️ el botón deshabilitado dice el motivo real, y no «sólo un administrador»', function () {
    /*
    | El bug que apareció probando: un ADMINISTRADOR que no podía borrar leía «Sólo un
    | administrador puede borrar un cliente definitivamente.». El motivo estaba bien
    | calculado por la política; lo pisaba el `authorizationMessage()` fijo de la acción,
    | porque `getAuthorizationResponseWithMessage()` reemplaza el mensaje de la `Response`
    | siempre que haya uno puesto, no sólo cuando falta.
    |
    | Mentir sobre el motivo es peor que no darlo: manda a la persona a revisar sus
    | permisos en vez de a desasignar el cliente.
    */
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $cliente->delete();
    usuarioCon(Rol::EMPLEADO)->update(['cliente_asignado_id' => $cliente->id]);

    $mensaje = Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->instance()
        ->getAction('forceDelete')
        ->getAuthorizationResponseWithMessage()
        ->message();

    expect($mensaje)
        ->toContain('asignado a 1 cuenta de panel')
        ->not->toContain('administrador');
});

test('y cuando el freno sí es el rol, lo dice', function () {
    // El respaldo del cierre: `porQueNo()` no tiene nada que decir sobre un cliente que
    // se puede borrar, y el único freno que queda es quien pide.
    $this->actingAs(usuarioCon(Rol::EMPLEADO));

    $cliente = Cliente::factory()->create(['user_id' => null]);
    $cliente->delete();

    $mensaje = Livewire::test(EditCliente::class, ['record' => $cliente->getKey()])
        ->instance()
        ->getAction('forceDelete')
        ->getAuthorizationResponseWithMessage()
        ->message();

    expect($mensaje)->toContain('administrador');
});
