<?php

use App\Models\MotivoBloqueo;
use App\Models\Rol;
use App\Models\User;
use App\Services\CredencialDeIntegracion;

/*
| La credencial con la que un tercero entra a la API de integración.
|
| ⚠️ Lo que estos tests fijan no es el formato de un token —eso es de Sanctum— sino las cuatro
| reglas que hacen que un token de vida larga sea aceptable: que nunca se emita con `*`, que
| los permisos sean explícitos, que rotar revoque y que el texto plano se vea una vez. Ver
| `CredencialDeIntegracion`.
*/

function unaCuentaDeIntegracion(): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);

    return User::factory()->create(['rol_id' => $rol->id]);
}

// ------------------------------------------------------------------ qué se emite

test('la credencial se emite con los permisos que se le piden', function () {
    $cuenta = unaCuentaDeIntegracion();

    (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::COTIZAR,
    ]);

    $token = $cuenta->tokens()->sole();

    expect($token->name)->toBe('Producción')
        ->and($token->abilities)->toBe([CredencialDeIntegracion::COTIZAR]);
});

test('nunca se emite con todos los permisos', function () {
    // ⚠️ `createToken()` sin permisos deja `['*']`, que pasa cualquier comprobación presente
    // y futura: un token emitido hoy alcanzaría endpoints que todavía no existen.
    $cuenta = unaCuentaDeIntegracion();

    (new CredencialDeIntegracion)->emitir($cuenta, null, array_keys(CredencialDeIntegracion::PERMISOS));

    expect($cuenta->tokens()->sole()->abilities)->not->toContain('*');
});

test('sin permisos no se emite nada', function () {
    $cuenta = unaCuentaDeIntegracion();

    expect(fn () => (new CredencialDeIntegracion)->emitir($cuenta, 'Vacía', []))
        ->toThrow(InvalidArgumentException::class);

    expect($cuenta->tokens()->count())->toBe(0);
});

test('un permiso inventado se descarta y no llega al token', function () {
    $cuenta = unaCuentaDeIntegracion();

    (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::LEER,
        'pedidos:borrar',
    ]);

    expect($cuenta->tokens()->sole()->abilities)->toBe([CredencialDeIntegracion::LEER]);
});

test('el texto plano se devuelve y lo que queda guardado es otra cosa', function () {
    $cuenta = unaCuentaDeIntegracion();

    $credencial = (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::CREAR,
    ]);

    $guardado = $cuenta->tokens()->sole()->token;

    expect($credencial->plainTextToken)->toBeString()->not->toBeEmpty()
        ->and($guardado)->not->toBe($credencial->plainTextToken)
        // El id viaja adelante del secreto, así que el token guardado no puede estar entero
        // en el texto plano ni al revés.
        ->and($credencial->plainTextToken)->not->toContain($guardado);
});

test('sin nombre se emite con el de siempre', function () {
    $cuenta = unaCuentaDeIntegracion();

    (new CredencialDeIntegracion)->emitir($cuenta, '   ', [CredencialDeIntegracion::CREAR]);

    expect($cuenta->tokens()->sole()->name)->toBe(CredencialDeIntegracion::NOMBRE_POR_OMISION);
});

// ------------------------------------------------------------------------ rotar

test('rotar revoca la credencial de ese nombre y deja las otras en pie', function () {
    $cuenta = unaCuentaDeIntegracion();
    $servicio = new CredencialDeIntegracion;

    $servicio->emitir($cuenta, 'Pruebas', [CredencialDeIntegracion::COTIZAR]);
    $vieja = $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    $nueva = $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    $tokens = $cuenta->tokens()->get();

    expect($tokens)->toHaveCount(2)
        ->and($tokens->pluck('name')->sort()->values()->all())->toBe(['Producción', 'Pruebas'])
        // La vieja ya no existe; la nueva sí.
        ->and($cuenta->tokens()->whereKey($vieja->accessToken->id)->exists())->toBeFalse()
        ->and($cuenta->tokens()->whereKey($nueva->accessToken->id)->exists())->toBeTrue();
});

test('revocar una no toca las demás', function () {
    $cuenta = unaCuentaDeIntegracion();
    $servicio = new CredencialDeIntegracion;

    $pruebas = $servicio->emitir($cuenta, 'Pruebas', [CredencialDeIntegracion::COTIZAR]);
    $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    expect($servicio->revocar($cuenta, $pruebas->accessToken->id))->toBeTrue()
        ->and($cuenta->tokens()->pluck('name')->all())->toBe(['Producción']);
});

test('la credencial de otra cuenta no se puede revocar', function () {
    $servicio = new CredencialDeIntegracion;
    $mia = unaCuentaDeIntegracion();
    $ajena = unaCuentaDeIntegracion();

    $suya = $servicio->emitir($ajena, 'Producción', [CredencialDeIntegracion::CREAR]);

    expect($servicio->revocar($mia, $suya->accessToken->id))->toBeFalse()
        ->and($ajena->tokens()->count())->toBe(1);
});

// ------------------------------------------------------------------- quién puede

test('sólo las cuentas de integración tienen credencial', function (string $rol) {
    $fila = Rol::query()->firstOrCreate(['rol' => $rol], ['display_rol' => $rol]);
    $cuenta = User::factory()->create(['rol_id' => $fila->id]);

    expect(CredencialDeIntegracion::porQueNo($cuenta))->toBeString();

    expect(fn () => (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::CREAR,
    ]))->toThrow(InvalidArgumentException::class);

    expect($cuenta->tokens()->count())->toBe(0);
})->with([Rol::ADMIN, Rol::EMPLEADO, Rol::RESTRINGIDO, Rol::CADETE, Rol::CLIENTE_APP]);

test('una cuenta sin rol tampoco, y no explota', function () {
    // Hay 20 cuentas sin `rol_id` en producción.
    $cuenta = User::factory()->create(['rol_id' => null]);

    expect(CredencialDeIntegracion::porQueNo($cuenta))->toContain('sin rol');
});

test('una cuenta dada de baja no recibe credencial', function () {
    $cuenta = unaCuentaDeIntegracion();
    $cuenta->delete();

    expect(CredencialDeIntegracion::porQueNo($cuenta->fresh()))->toContain('dada de baja');
});

test('una cuenta bloqueada tampoco, porque su token no entraría a ningún lado', function () {
    $motivo = MotivoBloqueo::query()->first()
        ?? MotivoBloqueo::query()->create(['codigo' => 'prueba', 'descripcion' => 'De prueba']);

    $cuenta = unaCuentaDeIntegracion();
    $cuenta->bloqueado = $motivo->codigo;
    $cuenta->save();

    expect(CredencialDeIntegracion::porQueNo($cuenta))->toContain('bloqueada');
});

// --------------------------------------------------------------- cómo se muestra

test('los permisos se leen en castellano y en orden', function () {
    $cuenta = unaCuentaDeIntegracion();

    (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::LEER,
        CredencialDeIntegracion::COTIZAR,
    ]);

    expect(CredencialDeIntegracion::comoTexto($cuenta->tokens()->sole()))->toBe([
        CredencialDeIntegracion::PERMISOS[CredencialDeIntegracion::COTIZAR],
        CredencialDeIntegracion::PERMISOS[CredencialDeIntegracion::LEER],
    ]);
});

test('un token con todos los permisos se dice como lo que es', function () {
    // No lo emite este servicio, pero las dos apps crean los suyos así: si alguna vez
    // aparece uno en una cuenta de integración, la pantalla tiene que mostrarlo y no
    // esconderlo detrás de una lista vacía.
    $cuenta = unaCuentaDeIntegracion();
    $cuenta->createToken('De una app');

    expect(CredencialDeIntegracion::comoTexto($cuenta->tokens()->sole()))
        ->toBe(['Todos los permisos (*)']);
});

test('las credenciales salen de la más nueva a la más vieja', function () {
    $cuenta = unaCuentaDeIntegracion();
    $servicio = new CredencialDeIntegracion;

    $servicio->emitir($cuenta, 'Vieja', [CredencialDeIntegracion::COTIZAR]);
    $cuenta->tokens()->update(['created_at' => now()->subDay()]);
    $servicio->emitir($cuenta, 'Nueva', [CredencialDeIntegracion::COTIZAR]);

    expect(CredencialDeIntegracion::suyas($cuenta)->pluck('name')->all())
        ->toBe(['Nueva', 'Vieja']);
});
