<?php

use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\ErrorLog;
use App\Models\LogEstadoPedido;
use App\Models\Mensaje;
use App\Models\MovimientoCobranzaSaldo;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Models\UserFoto;
use App\Services\BorradoDefinitivoDeCuenta;
use Illuminate\Support\Facades\DB;

/*
| Sacar de verdad una cuenta dada de baja.
|
| Lo que estos tests tienen que sostener es una sola cosa, y es la razón de ser del
| servicio: **la historia no se toca**. Un pedido que entregó un cadete, el renglón que
| dice quién cambió un estado y el movimiento de plata cobrada siguen valiendo después de
| que la persona se fue, y las estadísticas los leen. Por eso el borrado no los mueve ni
| los anula: se niega, y dice cuántos son.
|
| Medido sobre la copia de producción el 2026-12-18: de 1.440 cuentas dadas de baja, 11 no
| arrastran nada. El servicio existe para esas 11.
*/

/** Una cuenta dada de baja que no arrastra nada: el caso que sí se borra. */
function cuentaDadaDeBaja(string $rol = Rol::EMPLEADO): User
{
    $cuenta = usuarioCon($rol);
    $cuenta->delete();

    return $cuenta->refresh();
}

test('an account still in service is refused, because the logical deletion comes first', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);

    expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta))
        ->toContain('no está dada de baja');

    expect(fn () => (new BorradoDefinitivoDeCuenta)->ejecutar($cuenta))
        ->toThrow(RuntimeException::class);

    expect(User::withTrashed()->whereKey($cuenta->id)->exists())->toBeTrue();
});

test('an account that is in the history is refused, and the reason says how many rows', function () {
    // ⚠️ El corazón del servicio. `pedidos.user_id` es NO ACTION, así que esto no es una
    // cortesía: sin el freno, el forceDelete() sería un error de clave foránea.
    $cuenta = cuentaDadaDeBaja();
    Pedido::factory()->count(3)->create(['user_id' => $cuenta->id]);

    $motivo = BorradoDefinitivoDeCuenta::porQueNo($cuenta);

    expect($motivo)
        ->toContain('3 pedidos')
        ->toContain('no arrastran historia');

    expect(fn () => (new BorradoDefinitivoDeCuenta)->ejecutar($cuenta))
        ->toThrow(RuntimeException::class);

    // Y lo que importa de verdad: los pedidos siguen enteros, con su cuenta puesta.
    expect(Pedido::query()->where('user_id', $cuenta->id)->count())->toBe(3);
});

test('each of the six tables that point at users stops the deletion', function () {
    // Las seis que están con NO ACTION en el esquema. Si alguna dejara de frenar, el
    // borrado reventaría contra la base en vez de explicarse.
    $cadete = Cadete::factory()->create();

    $casos = [
        'pedidos' => fn (User $c) => Pedido::factory()->create(['user_id' => $c->id]),
        'registros del historial de estados' => fn (User $c) => LogEstadoPedido::factory()->create(['user_id' => $c->id]),
        'mensajes' => fn (User $c) => Mensaje::factory()->create(['user_id' => $c->id]),
        'movimientos de cobranza' => fn (User $c) => MovimientoCobranzaSaldo::factory()->create(['user_id' => $c->id]),
        'comercios de la app' => fn (User $c) => Cliente::factory()->create(['user_id' => $c->id]),
        'legajos de cadete' => fn (User $c) => Cadete::factory()->create(['user_id' => $c->id]),
    ];

    foreach ($casos as $queDice => $crear) {
        $cuenta = cuentaDadaDeBaja();

        expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta))->toBeNull();

        $crear($cuenta);

        expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta->refresh()))
            ->toContain($queDice);
    }

    expect($cadete->exists)->toBeTrue();
});

test('a row that was itself given up still stops the deletion', function () {
    // ⚠️ Una fila dada de baja sigue siendo una fila con la clave foránea puesta, y la
    // base no distingue. Sin `withTrashed()` el conteo diría cero y el borrado reventaría
    // igual: es la misma advertencia que BorradoDefinitivoDeCadete.
    $cuenta = cuentaDadaDeBaja();
    $pedido = Pedido::factory()->create(['user_id' => $cuenta->id]);
    $pedido->delete();

    expect($pedido->refresh()->trashed())->toBeTrue();
    expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta))->toContain('1 pedidos');
});

test('an account that drags nothing is deleted, and takes only what cannot outlive it', function () {
    $cuenta = cuentaDadaDeBaja();
    // Sin factory: la tabla tiene un CHECK sobre la forma de la ruta. Ver RutaDeArchivo.
    UserFoto::query()->create([
        'user_id' => $cuenta->id,
        'ruta_archivo' => 'user-fotos/2026/12/'.$cuenta->id.'.jpg',
    ]);
    $cuenta->createToken('prueba', ['pedidos:leer']);
    DB::table('sessions')->insert([
        'id' => 'sesion-de-prueba',
        'user_id' => $cuenta->id,
        'ip_address' => '127.0.0.1',
        'user_agent' => 'test',
        'payload' => '',
        'last_activity' => time(),
    ]);

    expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta))->toBeNull();

    $hecho = (new BorradoDefinitivoDeCuenta)->ejecutar($cuenta);

    expect(User::withTrashed()->whereKey($cuenta->id)->exists())->toBeFalse()
        // Las dos que se van por CASCADE.
        ->and(UserFoto::query()->where('user_id', $cuenta->id)->exists())->toBeFalse()
        ->and(DB::table('passkeys')->where('user_id', $cuenta->id)->exists())->toBeFalse()
        // Y las dos que hay que borrar a mano, porque no tienen clave foránea.
        ->and(DB::table('sessions')->where('user_id', $cuenta->id)->exists())->toBeFalse()
        ->and(DB::table('personal_access_tokens')->where('tokenable_id', $cuenta->id)->exists())->toBeFalse()
        ->and($hecho['sesiones'])->toBe(1)
        ->and($hecho['credenciales'])->toBe(1);
});

test('an error report survives the account it came from, without it', function () {
    // ⚠️ `error_logs.user_id` no tiene clave foránea a propósito: un reporte puede venir
    // de una cuenta que ya no está. Por eso no frena, y por eso se anula en vez de
    // borrarse: el reporte sigue siendo del error.
    $cuenta = cuentaDadaDeBaja();
    $reporte = ErrorLog::query()->create([
        'user_id' => $cuenta->id,
        'message' => 'algo se rompió',
    ]);

    expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta))->toBeNull();

    $hecho = (new BorradoDefinitivoDeCuenta)->ejecutar($cuenta);

    expect($hecho['reportes_sin_cuenta'])->toBe(1)
        ->and($reporte->refresh()->user_id)->toBeNull();
});

test('a courier account is sent to the screen that does know how to delete it', function () {
    // Es el caso más frecuente con diferencia —1.403 de las 1.440— y tiene su propia
    // pantalla, que sí mueve la historia y se lleva la cuenta con el legajo. Un «no se
    // puede» a secas haría buscar en el lugar equivocado.
    $cuenta = cuentaDadaDeBaja(Rol::CADETE);
    Cadete::factory()->create(['user_id' => $cuenta->id]);

    expect(BorradoDefinitivoDeCuenta::porQueNo($cuenta->refresh()))
        ->toContain('Cadetes → Dados de baja');
});

test('what the warning promises is what the rule allows', function () {
    // Una regla, dos lectores: la advertencia se arma con `queArrastra()` y el botón se
    // habilita con `porQueNo()`. Si se separan, la pantalla ofrece algo que después falla.
    $libre = cuentaDadaDeBaja();
    $conHistoria = cuentaDadaDeBaja();
    Mensaje::factory()->create(['user_id' => $conHistoria->id]);

    expect(BorradoDefinitivoDeCuenta::queArrastra($libre)['frena'])->toBe([])
        ->and(BorradoDefinitivoDeCuenta::porQueNo($libre))->toBeNull();

    expect(BorradoDefinitivoDeCuenta::queArrastra($conHistoria->refresh())['frena'])
        ->toHaveKey('mensajes')
        ->and(BorradoDefinitivoDeCuenta::porQueNo($conHistoria))->not->toBeNull();
});
