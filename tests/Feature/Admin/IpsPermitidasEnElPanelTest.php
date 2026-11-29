<?php

use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Cliente;
use App\Models\Rol;
use App\Models\User;
use App\Support\IpsPermitidas;
use Livewire\Livewire;

/*
| El campo con el que se carga la lista de IP de una cuenta de integración.
|
| ⚠️ **Lo que esto fija es que una línea mal escrita no entre.** Una lista con una línea que
| la comparación no entiende no es una lista a medias: es una cuenta que queda afuera de su
| propia API, porque con lista cargada lo que no coincide no pasa. El control en sí —y de
| dónde se lee la IP— está en `tests/Feature/Api/ClienteApi/V1/IpsPermitidasTest.php`.
*/

beforeEach(function () {
    $this->actingAs(usuarioCon(Rol::ADMIN));
});

function unaIntegracionParaEditar(?array $ips = null): User
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_API], ['display_rol' => 'Cliente API']);

    return User::factory()->create([
        'rol_id' => $rol->id,
        'name' => 'Integración de prueba',
        'ips_api_permitidas' => $ips,
        // ⚠️ Con cliente asignado porque el formulario lo exige para este rol —es a quién se
        // le factura lo que el tercero carga, de API 5/7—, así que sin él el `save()` falla
        // por otra cosa y la prueba no diría nada de la lista de IP.
        'cliente_asignado_id' => Cliente::factory()->create()->id,
    ]);
}

test('el campo se ve en una cuenta de integración y no en las otras', function () {
    /*
    | ⚠️ Sólo ahí significa algo: el control vive en el middleware de `api/clientesapi/*` y no
    | mira a ninguna otra cuenta. Un campo visible en todas prometería un control que para
    | las demás no existe.
    */
    Livewire::test(EditUser::class, ['record' => unaIntegracionParaEditar()->getRouteKey()])
        ->assertFormFieldExists('ips_api_permitidas');

    Livewire::test(EditUser::class, ['record' => usuarioCon(Rol::EMPLEADO)->getRouteKey()])
        ->assertFormFieldDoesNotExist('ips_api_permitidas');
});

test('se guarda una por línea, y lo guardado es una lista', function () {
    $cuenta = unaIntegracionParaEditar();

    Livewire::test(EditUser::class, ['record' => $cuenta->getRouteKey()])
        ->fillForm(['ips_api_permitidas' => "181.10.20.30\n45.6.7.0/24"])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cuenta->fresh()->ips_api_permitidas)->toBe(['181.10.20.30', '45.6.7.0/24']);
});

test('y una lista que se vacía vuelve a null, no a un arreglo vacío', function () {
    // ⚠️ Una sola forma de decir «sin lista»: la columna tiene un CHECK que no acepta `[]`.
    // Ver `IpsPermitidas::normalizar()` y la migración.
    $cuenta = unaIntegracionParaEditar(['181.10.20.30']);

    Livewire::test(EditUser::class, ['record' => $cuenta->getRouteKey()])
        ->fillForm(['ips_api_permitidas' => '   '])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cuenta->fresh()->ips_api_permitidas)->toBeNull();
});

test('el campo se llena con lo que ya está guardado', function () {
    // Si no, editar cualquier otra cosa de la cuenta borraría la lista sin avisar.
    Livewire::test(EditUser::class, [
        'record' => unaIntegracionParaEditar(['181.10.20.30', '45.6.7.0/24'])->getRouteKey(),
    ])->assertFormSet(['ips_api_permitidas' => "181.10.20.30\n45.6.7.0/24"]);
});

test('una línea que no es una IP ni un rango no se guarda', function (string $texto) {
    $cuenta = unaIntegracionParaEditar();

    Livewire::test(EditUser::class, ['record' => $cuenta->getRouteKey()])
        ->fillForm(['ips_api_permitidas' => $texto])
        ->call('save')
        ->assertHasFormErrors(['ips_api_permitidas']);

    expect($cuenta->fresh()->ips_api_permitidas)->toBeNull();
})->with([
    'un nombre de host' => ['servidor.example.com'],
    'una IP incompleta' => ['181.10.20'],
    'un prefijo imposible' => ['181.10.20.0/33'],
    // ⚠️ Una buena y una mala: la mala tiene que frenar a las dos, porque guardar la mitad
    // sería guardar una lista que no es la que se escribió.
    'una buena y una mala' => ["181.10.20.30\nservidor.example.com"],
]);

test('y tampoco se guardan más de las que entran', function () {
    // El tope es de legibilidad, no técnico: una lista que no se lee de un vistazo no se
    // revisa nunca. Ver `IpsPermitidas::MAXIMO`.
    $demasiadas = collect(range(1, IpsPermitidas::MAXIMO + 1))
        ->map(fn (int $n): string => '181.10.20.'.$n)
        ->implode("\n");

    Livewire::test(EditUser::class, ['record' => unaIntegracionParaEditar()->getRouteKey()])
        ->fillForm(['ips_api_permitidas' => $demasiadas])
        ->call('save')
        ->assertHasFormErrors(['ips_api_permitidas']);
});
