<?php

use App\Filament\Resources\Users\Actions\EmitirCredencial;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\RelationManagers\CredencialesRelationManager;
use App\Models\Rol;
use App\Models\User;
use App\Services\CredencialDeIntegracion;
use Livewire\Livewire;

/*
| La pantalla con la que se le emite la credencial a un tercero.
|
| ⚠️ Lo que estos tests fijan es que el botón aparezca donde tiene que aparecer y NO donde no:
| la cuenta de un empleado o de un cadete no tiene credencial de API, y un botón que se dibuja
| y después falla es peor que no tenerlo. El resto —que no se emita con `*`, que rotar revoque—
| está en `tests/Feature/Panel/CredencialDeIntegracionTest.php`, sobre el servicio.
*/

beforeEach(function () {
    $this->actingAs(usuarioCon(Rol::ADMIN));
});

function unaCuentaDeApiEnElPanel(): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);

    return User::factory()->create(['rol_id' => $rol->id, 'name' => 'Integración de prueba']);
}

// --------------------------------------------------------------- dónde aparece

test('the button is only on integration accounts', function () {
    $integracion = unaCuentaDeApiEnElPanel();
    $empleado = usuarioCon(Rol::EMPLEADO);

    Livewire::test(ListUsers::class)
        ->assertTableActionVisible('emitirCredencial', record: $integracion)
        ->assertTableActionHidden('emitirCredencial', record: $empleado);
});

test('and not on an integration account that was closed', function () {
    // Su token no entraría a ningún lado, así que emitirlo sería emitir contra nada.
    $cuenta = unaCuentaDeApiEnElPanel();
    $cuenta->delete();

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden('emitirCredencial', record: $cuenta->fresh());
});

test('the credentials list only shows up for integration accounts', function () {
    expect(CredencialesRelationManager::canViewForRecord(unaCuentaDeApiEnElPanel(), EditUser::class))
        ->toBeTrue()
        ->and(CredencialesRelationManager::canViewForRecord(usuarioCon(Rol::EMPLEADO), EditUser::class))
        ->toBeFalse();
});

// ------------------------------------------------------------------- emitir

test('issuing a credential leaves one token with the chosen permissions', function () {
    $cuenta = unaCuentaDeApiEnElPanel();

    Livewire::test(ListUsers::class)
        ->callTableAction('emitirCredencial', record: $cuenta, data: [
            'nombre' => 'Producción',
            'permisos' => [CredencialDeIntegracion::COTIZAR, CredencialDeIntegracion::CREAR],
        ])
        ->assertHasNoTableActionErrors();

    $token = $cuenta->tokens()->sole();

    expect($token->name)->toBe('Producción')
        ->and($token->abilities)->toBe([
            CredencialDeIntegracion::COTIZAR,
            CredencialDeIntegracion::CREAR,
        ])
        // ⚠️ Lo que más importa de esta pantalla: nunca un `*`.
        ->and($token->abilities)->not->toContain('*');
});

test('without permissions it does not issue anything', function () {
    // ⚠️ No es validación de formulario por prolijidad: `createToken()` sin permisos deja
    // `['*']`, así que una credencial «sin permisos» sería total.
    $cuenta = unaCuentaDeApiEnElPanel();

    Livewire::test(ListUsers::class)
        ->callTableAction('emitirCredencial', record: $cuenta, data: [
            'nombre' => 'Producción',
            'permisos' => [],
        ])
        ->assertHasTableActionErrors(['permisos']);

    expect($cuenta->tokens()->count())->toBe(0);
});

test('the plain token is shown once, and never again', function () {
    $cuenta = unaCuentaDeApiEnElPanel();

    // ⚠️ Que el aviso sea persistente es la mitad del asunto: uno que se va solo deja al
    // operador con una credencial que no puede volver a leer y que ya revocó la anterior.
    // Que el texto plano exista y no sea lo guardado lo fija el test del servicio.
    Livewire::test(ListUsers::class)
        ->callTableAction('emitirCredencial', record: $cuenta, data: [
            'nombre' => 'Producción',
            'permisos' => [CredencialDeIntegracion::CREAR],
        ])
        ->assertNotified('Credencial emitida: copiala ahora');

    // Y la pantalla de la cuenta, que es la que se puede volver a abrir, no lo muestra:
    // de un token sólo queda el hash.
    Livewire::test(CredencialesRelationManager::class, [
        'ownerRecord' => $cuenta->fresh(),
        'pageClass' => EditUser::class,
    ])
        ->assertSuccessful()
        ->assertSee('Producción')
        ->assertDontSee($cuenta->tokens()->sole()->token);
});

// -------------------------------------------------------------------- rotar

test('issuing again with the same name revokes the previous one', function () {
    $cuenta = unaCuentaDeApiEnElPanel();
    $vieja = (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [
        CredencialDeIntegracion::CREAR,
    ]);

    Livewire::test(ListUsers::class)
        ->callTableAction('emitirCredencial', record: $cuenta, data: [
            'nombre' => 'Producción',
            'permisos' => [CredencialDeIntegracion::CREAR],
        ]);

    expect($cuenta->tokens()->count())->toBe(1)
        ->and($cuenta->tokens()->whereKey($vieja->accessToken->id)->exists())->toBeFalse();
});

test('and the warning before replacing a credential in use says which one', function () {
    // ⚠️ Es la parte que evita el accidente: emitir con un nombre que ya existe deja sin
    // funcionar, en el momento, la credencial que el tercero está usando. El operador tiene
    // que saberlo antes de apretar, y con qué nombre.
    $cuenta = unaCuentaDeApiEnElPanel();

    expect((string) EmitirCredencial::queVaAPasar($cuenta))
        ->not->toContain('ya tiene credencial');

    (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    expect((string) EmitirCredencial::queVaAPasar($cuenta->fresh()))
        ->toContain('ya tiene credencial')
        ->toContain('Producción');
});

// ------------------------------------------------------------------ revocar

test('revoking removes the token', function () {
    $cuenta = unaCuentaDeApiEnElPanel();
    $servicio = new CredencialDeIntegracion;
    $pruebas = $servicio->emitir($cuenta, 'Pruebas', [CredencialDeIntegracion::COTIZAR]);
    $servicio->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    Livewire::test(CredencialesRelationManager::class, [
        'ownerRecord' => $cuenta,
        'pageClass' => EditUser::class,
    ])
        ->callTableAction('delete', record: $pruebas->accessToken->id);

    expect($cuenta->tokens()->pluck('name')->all())->toBe(['Producción']);
});

// ------------------------------------------------------- qué se ve de cada una

test('the list answers whether the integration is alive', function () {
    $cuenta = unaCuentaDeApiEnElPanel();
    (new CredencialDeIntegracion)->emitir($cuenta, 'Producción', [CredencialDeIntegracion::CREAR]);

    $cuenta->tokens()->update(['last_used_at' => now()->subDays(3)]);

    Livewire::test(CredencialesRelationManager::class, [
        'ownerRecord' => $cuenta->fresh(),
        'pageClass' => EditUser::class,
    ])
        ->assertSuccessful()
        ->assertSee('Producción')
        // En castellano, no `pedidos:crear`.
        ->assertSee(CredencialDeIntegracion::PERMISOS[CredencialDeIntegracion::CREAR])
        ->assertSee(now()->subDays(3)->format('d/m/Y'));
});
