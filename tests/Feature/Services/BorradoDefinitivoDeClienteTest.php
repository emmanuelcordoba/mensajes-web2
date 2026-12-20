<?php

use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Services\BorradoDefinitivoDeCliente;
use Illuminate\Support\Facades\Log;

/*
| Borrarle los datos a un cliente.
|
| Son dos caminos y el servicio elige solo: si nada apunta a la fila, la fila se va; si
| hay pedidos, la fila se queda vacía porque `pedidos.cliente_id` es NO ACTION y los
| pedidos son historia que la liquidación de los cadetes lee.
|
| Lo que más vale de estos tests es el de `withTrashed()`. Dar de baja un cliente da de
| baja sus pedidos, así que el caso NORMAL de un cliente dado de baja es tener pedidos
| borrados apuntándole. Un conteo sin `withTrashed()` diría cero, se intentaría sacar la
| fila, y reventaría contra la clave foránea: exactamente el 500 que vino a tapar esto.
*/

test('no se le borran los datos a un cliente que no está dado de baja', function (): void {
    $cliente = Cliente::factory()->create();

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente))
        ->toContain('no está dado de baja');
});

test('un cliente que no arrastra nada pierde la fila', function (): void {
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $id = $cliente->id;
    $cliente->delete();

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente))->toBeNull()
        ->and(BorradoDefinitivoDeCliente::seSacaLaFila($cliente))->toBeTrue();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect($hecho['se_saco_la_fila'])->toBeTrue()
        ->and($hecho['cuenta'])->toBeNull()
        ->and(Cliente::withTrashed()->find($id))->toBeNull();
});

test('⚠️ un cliente con pedidos conserva la fila, vacía', function (): void {
    /*
    | Es el caso que antes se negaba, y es el que importa: el cliente que llegó a
    | trabajar. La fila no se puede sacar —la apunta el pedido—, así que lo que se borra
    | es lo de adentro.
    */
    $cliente = Cliente::factory()->create([
        'user_id' => null,
        'nombre' => 'Panadería La Esquina',
        'direccion' => 'San Martín 450',
        'telefono' => '3514445566',
    ]);
    Pedido::factory()->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente))->toBeNull()
        ->and(BorradoDefinitivoDeCliente::seSacaLaFila($cliente))->toBeFalse();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    $quedo = Cliente::withTrashed()->find($cliente->id);

    expect($hecho['se_saco_la_fila'])->toBeFalse()
        ->and($quedo)->not->toBeNull()
        ->and($quedo->nombre_mostrado)->toBe(BorradoDefinitivoDeCliente::NOMBRE)
        ->and($quedo->direccion)->toBe(BorradoDefinitivoDeCliente::SIN_DATO)
        ->and($quedo->telefono)->toBe(BorradoDefinitivoDeCliente::SIN_DATO)
        ->and($quedo->anonimizado_at)->not->toBeNull()
        // Sigue dado de baja: borrarle los datos no lo devuelve a los listados.
        ->and($quedo->trashed())->toBeTrue()
        // Y conserva el número, que es con lo que la oficina busca el pedido viejo.
        ->and($quedo->numero)->toBe($cliente->numero);
});

test('⚠️ un pedido DADO DE BAJA cuenta igual, que es el caso normal', function (): void {
    // `BajaDeCliente` da de baja los pedidos del cliente, pero la fila sigue apuntando.
    // Sin `withTrashed()` el conteo diría cero y se intentaría sacar la fila: 500.
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $pedido = Pedido::factory()->create(['cliente_id' => $cliente->id]);
    $pedido->delete();
    $cliente->delete();

    expect(BorradoDefinitivoDeCliente::seSacaLaFila($cliente))->toBeFalse();

    (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect(Cliente::withTrashed()->find($cliente->id))->not->toBeNull();
});

test('⚠️ al pedido se le borran el nombre y el teléfono, y nada más', function (): void {
    /*
    | ⚠️ **ESTE ES EL TEST QUE FIJA LA DECISIÓN.** El pedido guarda su propia copia de los
    | datos del cliente: medido en producción, el 70% repite su teléfono y el 46% su
    | dirección. Si no se tocaran, borrar el cliente no borraría nada.
    |
    | Y la dirección se CONSERVA a propósito: es dato personal, pero también es adónde fue
    | el cadete, y es lo que permite reconstruir un reclamo viejo.
    */
    $cliente = Cliente::factory()->create(['user_id' => null, 'telefono' => '3514445566']);
    $pedido = Pedido::factory()->create([
        'cliente_id' => $cliente->id,
        'nombre_cliente' => 'Panadería La Esquina',
        'telefono' => '3514445566',
        'direccion' => 'San Martín 450',
        'destino' => 'Colón 1200',
        'detalle' => 'Dos cajas',
        'responsable' => 'Marta',
        'valor' => '1500.00',
    ]);
    $cliente->delete();

    (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    $pedido->refresh();

    expect($pedido->telefono)->toBeNull()
        // Reemplazado y no anulado: ver `datosDelPedido()`.
        ->and($pedido->nombre_cliente)->toBe(BorradoDefinitivoDeCliente::NOMBRE)
        // Lo que NO se toca.
        ->and($pedido->direccion)->toBe('San Martín 450')
        ->and($pedido->destino)->toBe('Colón 1200')
        ->and($pedido->detalle)->toBe('Dos cajas')
        ->and($pedido->responsable)->toBe('Marta')
        ->and($pedido->valor)->toBe('1500.00')
        ->and($pedido->cliente_id)->toBe($cliente->id);
});

test('⚠️ y el pedido sigue teniendo a quién nombrar', function (): void {
    // La trampa: `belongsTo` no trae los dados de baja, así que `nombreDelCliente()` se
    // cae al nombre suelto. Con NULL ahí, el pedido quedaría sin nadie.
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $pedido = Pedido::factory()->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect($pedido->fresh()->nombreDelCliente())->toBe(BorradoDefinitivoDeCliente::NOMBRE);
});

test('las direcciones guardadas se borran, por los dos caminos', function (): void {
    // Es la libreta del cliente: dato personal puro, sin nada histórico colgando. Antes
    // frenaba el borrado; ahora se va con él.
    $cliente = Cliente::factory()->create(['user_id' => null]);
    DireccionCliente::factory()->count(2)->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente))->toBeNull();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect($hecho['direcciones'])->toBe(2)
        ->and(DireccionCliente::withTrashed()->where('cliente_id', $cliente->id)->count())->toBe(0);
});

test('⚠️ una cuenta de panel que lo tiene asignado sigue frenando', function (): void {
    // Lo único que todavía niega, y a propósito: no es historia sino un permiso vigente.
    // Se desasigna y listo, y por eso el mensaje lo dice.
    $cliente = Cliente::factory()->create(['user_id' => null]);
    $cliente->delete();
    usuarioCon(Rol::EMPLEADO)->update(['cliente_asignado_id' => $cliente->id]);

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente))
        ->toContain('asignado a 1 cuenta de panel')
        ->toContain('desasignalo');
});

test('la cuenta de la app se borra entera cuando no arrastra nada', function (): void {
    $cuenta = usuarioCon(Rol::CLIENTE_APP);
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    $cliente->delete();
    $cuenta->delete();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect($hecho['se_saco_la_cuenta'])->toBeTrue()
        ->and(User::withTrashed()->find($cuenta->id))->toBeNull();
});

test('⚠️ el propio comercio no frena a su cuenta', function (): void {
    // Para la cuenta, el cliente que se está por borrar es un «comercio de la app». Sin
    // descontarlo, la advertencia diría que la cuenta no se puede sacar, siempre.
    $cuenta = usuarioCon(Rol::CLIENTE_APP);
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    $cliente->delete();
    $cuenta->delete();

    expect(BorradoDefinitivoDeCliente::queArrastra($cliente)['se_saca_la_cuenta'])->toBeTrue();
});

test('⚠️ una cuenta con pedidos propios se vacía en vez de borrarse', function (): void {
    /*
    | `pedidos.user_id` apunta a `users` con NO ACTION, y son 3.322 de los 7.316 clientes
    | con cuenta los que tienen pedidos cargados por ella. La fila no sale; lo que sale es
    | lo que identifica a la persona.
    */
    $cuenta = usuarioCon(Rol::CLIENTE_APP);
    $correoReal = $cuenta->email;
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    Pedido::factory()->create(['user_id' => $cuenta->id, 'cliente_id' => $cliente->id]);
    $cliente->delete();
    $cuenta->delete();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    $quedo = User::withTrashed()->find($cuenta->id);

    expect($hecho['se_saco_la_cuenta'])->toBeFalse()
        ->and($quedo)->not->toBeNull()
        ->and($quedo->name)->toBe('Cuenta borrada')
        ->and($quedo->password)->toBeNull()
        ->and($quedo->anonimizada_at)->not->toBeNull()
        ->and($quedo->email)->not->toBe($correoReal)
        // ⚠️ Y esto es parte del borrado, no un efecto secundario: el mail es UNIQUE, así
        // que si quedara puesto la persona no podría volver a registrarse con el suyo.
        ->and(User::withTrashed()->where('email', $correoReal)->exists())->toBeFalse();
});

test('no se le borran los datos dos veces', function (): void {
    $cliente = Cliente::factory()->create(['user_id' => null]);
    Pedido::factory()->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect(BorradoDefinitivoDeCliente::porQueNo($cliente->fresh()))
        ->toContain('ya le borraron los datos');
});

test('ejecutar se niega aunque lo llamen directo', function (): void {
    // La pantalla ya pregunta lo mismo; esto es la red por si algo cambió en el medio.
    $cliente = Cliente::factory()->create();

    expect(fn () => (new BorradoDefinitivoDeCliente)->ejecutar($cliente))
        ->toThrow(RuntimeException::class, 'no está dado de baja');
});

test('queda escrito en el log, con quién lo hizo y con el nombre viejo', function (): void {
    // El nombre viejo va en el renglón porque después de esto no está en ningún otro lado.
    Log::spy();

    $autor = usuarioCon(Rol::ADMIN);
    $cliente = Cliente::factory()->create(['user_id' => null, 'nombre' => 'Panadería La Esquina']);
    Pedido::factory()->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    (new BorradoDefinitivoDeCliente)->ejecutar($cliente, $autor);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $que, array $datos): bool => $que === 'Borrado de datos de cliente'
            && str_contains($datos['cliente'], 'Panadería La Esquina')
            && $datos['se_saco_la_fila'] === false
            && $datos['autor'] === $autor->email)
        ->once();
});

test('la advertencia dice qué camino va a tomar y con cuántos pedidos', function (): void {
    $cliente = Cliente::factory()->create(['user_id' => null]);
    Pedido::factory()->count(3)->create(['cliente_id' => $cliente->id]);
    DireccionCliente::factory()->create(['cliente_id' => $cliente->id]);
    $cliente->delete();

    $arrastra = BorradoDefinitivoDeCliente::queArrastra($cliente);

    expect($arrastra['se_saca_la_fila'])->toBeFalse()
        ->and($arrastra['pedidos'])->toBe(3)
        ->and($arrastra['direcciones'])->toBe(1)
        ->and($arrastra['cuenta'])->toBeNull();
});

test('⚠️ una cuenta que sigue en servicio se da de baja y se resuelve igual', function (): void {
    /*
    | ⚠️ **ESTO ES UN BUG QUE APARECIÓ PROBANDO, no una hipótesis.** El cliente 11000 de
    | producción está dado de baja y su cuenta de la app no: la baja vieja no se la
    | llevó. Los dos servicios de la cuenta exigen una cuenta dada de baja, así que
    | tiraban `RuntimeException`, la transacción volvía atrás entera, y la pantalla se
    | quedaba con el cartel de confirmación puesto como si el botón no hiciera nada.
    |
    | Y además corresponde darla de baja: dejar viva la cuenta de alguien a quien se le
    | borraron los datos es dejarlo entrar a la app.
    */
    $cuenta = usuarioCon(Rol::CLIENTE_APP);
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    Pedido::factory()->create(['user_id' => $cuenta->id, 'cliente_id' => $cliente->id]);

    // Sólo el cliente se da de baja. La cuenta queda viva, que es el caso de producción.
    $cliente->delete();

    expect($cuenta->fresh()->trashed())->toBeFalse()
        ->and(BorradoDefinitivoDeCliente::porQueNo($cliente))->toBeNull()
        ->and(BorradoDefinitivoDeCliente::queArrastra($cliente)['cuenta_en_servicio'])->toBeTrue();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    $quedo = User::withTrashed()->find($cuenta->id);

    expect($hecho['se_saco_la_cuenta'])->toBeFalse()
        ->and($quedo->trashed())->toBeTrue()
        ->and($quedo->anonimizada_at)->not->toBeNull()
        ->and($quedo->password)->toBeNull()
        // Y el cliente quedó vaciado, que es lo que la transacción deshacía entera.
        ->and(Cliente::withTrashed()->find($cliente->id)->anonimizado_at)->not->toBeNull();
});

test('⚠️ y si esa cuenta no arrastra nada, se borra entera', function (): void {
    // El mismo caso sin pedidos de la cuenta: la baja se la damos nosotros y después sí
    // sale la fila.
    $cuenta = usuarioCon(Rol::CLIENTE_APP);
    $cliente = Cliente::factory()->create(['user_id' => $cuenta->id]);
    $cliente->delete();

    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($cliente);

    expect($hecho['se_saco_la_cuenta'])->toBeTrue()
        ->and(User::withTrashed()->find($cuenta->id))->toBeNull();
});
