<?php

use App\Filament\Resources\Clientes\Schemas\ClienteForm;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Notifications\InvitacionParaElegirContrasena;
use Filament\Forms\Components\Field;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
| La pantalla de cuentas de /admin.
|
| Lo que más vale de estos tests es el primero. El recurso se generó con `--generate`,
| que arma el formulario y la tabla leyendo las columnas, y dejó puestos el código de
| verificación y el segundo factor. O sea: la plantilla no sabe que esos campos no se
| muestran, y los vuelve a poner cada vez que alguien corra el generador de nuevo.
*/

beforeEach(function () {
    $this->actingAs(usuarioCon(Rol::ADMIN));
});

/**
 * El id de un rol, creándolo si hace falta.
 *
 * ⚠️ En la base de tests los roles no existen hasta que alguien los crea: `usuarioCon()`
 * crea el suyo y nada más. Buscar el id con `value()` devolvía null en silencio, y el
 * formulario respondía «el rol es obligatorio» por una razón que no era la del test.
 *
 * Con nombre propio porque una función declarada en un archivo de tests es global.
 */
function idDelRol(string $rol): int
{
    return Rol::query()
        ->firstOrCreate(['rol' => $rol], ['display_rol' => ucfirst($rol)])
        ->id;
}

test('the sensitive columns the generator added are not on the screen', function () {
    // ⚠️ Con `codigo_de_verificacion` se le cambia la contraseña a cualquiera: por eso
    // está en #[Hidden] del modelo desde SEC-10. Los otros dos son el segundo factor de
    // la persona, que no es de nadie más.
    Livewire::test(CreateUser::class)
        ->assertFormFieldDoesNotExist('codigo_de_verificacion')
        ->assertFormFieldDoesNotExist('codigo_generado_at')
        ->assertFormFieldDoesNotExist('two_factor_secret')
        ->assertFormFieldDoesNotExist('two_factor_recovery_codes');
});

test('the verification code of a user never reaches the listing', function () {
    $conCodigo = usuarioCon(Rol::EMPLEADO);
    $conCodigo->forceFill(['codigo_de_verificacion' => 483927])->save();

    Livewire::test(ListUsers::class)
        ->assertSuccessful()
        ->assertDontSee('483927');
});

test('a new account is stored without a password, with the email normalised, and gets the email', function () {
    Notification::fake();

    // ⚠️ La pantalla no pide contraseña: la cuenta nace sin ninguna y la elige quien la va
    // a usar, desde el enlace que recibe por correo. Ver App\Support\InvitacionDeCuenta.
    Livewire::test(CreateUser::class)
        ->assertFormFieldDoesNotExist('password')
        ->assertFormFieldDoesNotExist('password_confirmation')
        ->fillForm([
            'name' => 'Paula',
            // Con mayúsculas y espacios a propósito.
            'email' => '  Paula@Mensajes.Test  ',
            'rol_id' => idDelRol(Rol::EMPLEADO),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $creada = User::query()->where('name', 'Paula')->sole();

    expect($creada->email)->toBe('paula@mensajes.test')
        ->and($creada->password)->toBeNull()
        ->and($creada->esperaContrasena())->toBeTrue();

    /*
    | ⚠️ Esto es lo que más vale del test. El alta de /admin es otra pantalla que la de
    | /panel, y el correo lo manda un `afterCreate` de la página: si alguien lo saca, no
    | falla nada —la cuenta se crea igual— y queda una cuenta que no puede entrar y nadie
    | avisado.
    */
    Notification::assertSentTo($creada, InvitacionParaElegirContrasena::class);
});

test('the account can be sent the email again from its own screen', function () {
    Notification::fake();

    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['password' => null])->save();

    Livewire::test(EditUser::class, ['record' => $cuenta->getKey()])
        ->assertActionVisible('reenviar_invitacion')
        ->callAction('reenviar_invitacion');

    Notification::assertSentTo($cuenta, InvitacionParaElegirContrasena::class);

    // Y el botón no está cuando ya eligió la contraseña: ese enlace no abriría nada.
    $cuenta->forceFill(['password' => 'ya-tiene-una'])->save();

    Livewire::test(EditUser::class, ['record' => $cuenta->getKey()])
        ->assertActionHidden('reenviar_invitacion');
});

test('when editing, a password can still be written by hand', function () {
    // Los dos campos existen sólo al editar, y hacen falta para cuando alguien perdió el
    // acceso y no puede recibir el correo.
    $cuenta = usuarioCon(Rol::EMPLEADO);

    Livewire::test(EditUser::class, ['record' => $cuenta->getKey()])
        ->assertFormFieldExists('password')
        ->fillForm([
            'password' => 'ochochar',
            'password_confirmation' => 'ochochar',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(Hash::check('ochochar', $cuenta->refresh()->password))->toBeTrue();
});

test('a password shorter than eight characters is refused when editing', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);

    Livewire::test(EditUser::class, ['record' => $cuenta->getKey()])
        ->fillForm([
            'password' => 'siete12',
            'password_confirmation' => 'siete12',
        ])
        ->call('save')
        ->assertHasFormErrors(['password']);
});

test('an email already taken by an account that was deleted is refused', function () {
    // ⚠️ El caso que no es obvio y el que frenó la migración: `users.email` es UNIQUE a
    // secas, así que una cuenta dada de baja SIGUE ocupando su email. Si la validación
    // mirara sólo las vivas, esto pasaría el formulario y reventaría contra el índice.
    // Ver DATA-7.
    $baja = usuarioCon(Rol::EMPLEADO);
    $baja->forceFill(['email' => 'ocupado@mensajes.test'])->save();
    $baja->delete();

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Otro',
            'email' => 'ocupado@mensajes.test',
            'rol_id' => idDelRol(Rol::EMPLEADO),
        ])
        ->call('create')
        ->assertHasFormErrors(['email']);
});

test('editing without touching the password leaves it alone', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $antes = $cuenta->password;

    Livewire::test(EditUser::class, ['record' => $cuenta->getKey()])
        ->fillForm(['name' => 'Nombre nuevo'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($cuenta->refresh()->name)->toBe('Nombre nuevo')
        ->and($cuenta->password)->toBe($antes);
});

test('the shop an account can see is only asked for when the role is a shop', function () {
    $comercio = Cliente::factory()->create();

    Livewire::test(CreateUser::class)
        ->fillForm(['rol_id' => idDelRol(Rol::EMPLEADO)])
        ->assertFormFieldHidden('cliente_asignado_id')
        ->fillForm(['rol_id' => idDelRol(Rol::RESTRINGIDO)])
        ->assertFormFieldVisible('cliente_asignado_id')
        ->fillForm([
            'name' => 'El comercio',
            'email' => 'comercio@mensajes.test',
            'cliente_asignado_id' => $comercio->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::query()->where('name', 'El comercio')->sole()->cliente_asignado_id)
        ->toBe($comercio->id);
});

test('and an integration is asked for its client too, with the other wording', function () {
    /*
    | ⚠️ El mismo campo, otra cosa: para un comercio es qué pedidos ve, para una integración
    | es **a quién se le factura** lo que carga por la API (API 5/7). Una sola etiqueta tendría
    | que mentir en uno de los dos, así que cambia con el rol.
    */
    $cliente = Cliente::factory()->create();

    Livewire::test(CreateUser::class)
        ->fillForm(['rol_id' => idDelRol(Rol::CLIENTE_API)])
        ->assertFormFieldVisible('cliente_asignado_id')
        ->fillForm([
            'name' => 'La integración',
            'email' => 'integracion@mensajes.test',
        ])
        ->call('create')
        // Sin cliente no se crea: sería una integración cargando pedidos que no tienen a
        // quién imputarse.
        ->assertHasFormErrors(['cliente_asignado_id']);

    Livewire::test(CreateUser::class)
        ->fillForm([
            'rol_id' => idDelRol(Rol::CLIENTE_API),
            'name' => 'La integración',
            'email' => 'integracion@mensajes.test',
            'cliente_asignado_id' => $cliente->id,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(User::query()->where('name', 'La integración')->sole()->cliente_asignado_id)
        ->toBe($cliente->id);
});

test('the listing starts on the panel accounts, like the old screen did', function () {
    $empleado = usuarioCon(Rol::EMPLEADO);
    $delApp = usuarioCon('cliente_app');

    Livewire::test(ListUsers::class)
        ->assertCanSeeTableRecords([$empleado])
        ->assertCanNotSeeTableRecords([$delApp]);
});

test('the panel filter can be turned off, which the old screen could not', function () {
    $delApp = usuarioCon('cliente_app');

    Livewire::test(ListUsers::class)
        ->filterTable('del_panel', false)
        ->assertCanSeeTableRecords([$delApp]);
});

test('nobody can delete their own account from the listing', function () {
    // ⚠️ El siguiente clic sería contra una cuenta que ya no entra.
    $yo = auth()->user();

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('delete', $yo);
});

test('nobody can change their own role from the form', function () {
    // Bajarse el rol es perder /admin en el mismo clic.
    $yo = auth()->user();

    Livewire::test(EditUser::class, ['record' => $yo->getKey()])
        ->assertFormFieldDisabled('rol_id');
});
test('the permanent deletion is offered only on an account that was given up', function () {
    // La baja lógica va primero: sobre una cuenta en servicio el botón no existe.
    $enServicio = usuarioCon(Rol::EMPLEADO);
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden('forceDelete', $enServicio)
        ->assertTableActionVisible('forceDelete', $deBaja);
});

test('the button is there but disabled when the account is in the history', function () {
    // ⚠️ Deshabilitado y no escondido, a propósito: «no se puede» a secas haría que
    // alguien lo intente de nuevo mañana. El motivo lo pone `authorizationTooltip()` desde
    // la política, y es un dato que se puede ir a comprobar.
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();
    Pedido::factory()->count(2)->create(['user_id' => $deBaja->id]);

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableActionDisabled('forceDelete', $deBaja);

    expect(Pedido::query()->where('user_id', $deBaja->id)->count())->toBe(2);
});

test('deleting from the listing takes the row and leaves the history alone', function () {
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    // Un pedido de otra cuenta: lo que no se tiene que mover.
    $ajeno = Pedido::factory()->create(['user_id' => usuarioCon(Rol::EMPLEADO)->id]);

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->callTableAction('forceDelete', $deBaja)
        ->assertHasNoTableActionErrors();

    expect(User::withTrashed()->whereKey($deBaja->id)->exists())->toBeFalse()
        ->and($ajeno->refresh()->user_id)->not->toBeNull();
});

test('nobody deletes their own account for good either', function () {
    // Vale lo mismo que para la baja, y además una cuenta que entró no está dada de baja,
    // así que este botón nunca debería aparecer sobre ella.
    $yo = auth()->user();

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableActionHidden('forceDelete', $yo);
});

test('⚠️ y el botón deshabilitado dice el motivo real, no «sólo un administrador»', function () {
    /*
    | El mismo bug que apareció probando el borrado de clientes, y acá estaba igual: un
    | texto fijo en `authorizationMessage()` **pisa el motivo de la política**, porque
    | `getAuthorizationResponseWithMessage()` lo reemplaza siempre que haya uno puesto, no
    | sólo cuando falta. Un administrador leía que el problema era su rol.
    */
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();
    Pedido::factory()->count(2)->create(['user_id' => $deBaja->id]);

    Livewire::test(ListUsers::class)
        ->filterTable('trashed', true)
        ->assertTableActionDisabled('forceDelete', $deBaja)
        ->assertSee('2 pedidos');
});

test('⚠️ el cliente se puede dar de alta sin salir del formulario de la cuenta', function () {
    /*
    | Es el agujero que tenía la pantalla: la cuenta no se guarda sin cliente y el buscador
    | sólo encuentra los que ya existen, así que con el cliente sin cargar había que irse a
    | Clientes y volver a empezar. El camino entero, de una: se crea el cliente desde el
    | modal del select y con ese id se guarda la cuenta.
    */
    Livewire::test(CreateUser::class)
        ->fillForm(['rol_id' => idDelRol(Rol::CLIENTE_API)])
        ->assertFormFieldVisible('cliente_asignado_id')
        ->callFormComponentAction('cliente_asignado_id', 'createOption', [
            'nombre' => 'Farmacia del Centro',
            'direccion' => 'San Luis 514',
            'telefono' => '3815551234',
            'nombre_empleado' => 'Marcela',
        ])
        ->assertHasNoFormComponentActionErrors()
        ->fillForm([
            'name' => 'La integración',
            'email' => 'integracion@mensajes.test',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $cliente = Cliente::query()->where('nombre', 'Farmacia del Centro')->sole();

    expect($cliente->direccion)->toBe('San Luis 514')
        ->and($cliente->telefono)->toBe('3815551234')
        ->and($cliente->nombre_empleado)->toBe('Marcela')
        // ⚠️ El número no se pidió y aun así está: lo puso `clientes_numero_seq`. Si algún
        // día el alta rápida lo pide, la secuencia deja de avanzar y el alta que falla es
        // la de otro cliente.
        ->and($cliente->numero)->toBeGreaterThan(0)
        // Columna generada por PostgreSQL. Ver LeeLoQueEscribeLaBase.
        ->and($cliente->nombre_mostrado)->toBe('Farmacia del Centro');

    expect(User::query()->where('name', 'La integración')->sole()->cliente_asignado_id)
        ->toBe($cliente->id);
});

test('⚠️ el alta rápida no pide el número, y pide exactamente los campos del cliente', function () {
    /*
    | ⚠️ Esto fija por qué los campos salen de un método propio y no de la sección entera
    | de `ClienteForm`: ahí `numero` está con `visibleOn('edit')`, y adentro de un modal
    | abierto desde la **edición** de una cuenta la operación es `edit`, así que se habría
    | mostrado justo donde no va. El número lo asigna la secuencia.
    |
    | Y de paso fija los cuatro campos: es la lista que /panel valida en
    | `GuardarClienteRequest`, y si acá se agrega uno que allá no está, las dos altas de
    | cliente se separan.
    */
    $nombres = array_map(
        fn (Field $campo): string => $campo->getName(),
        ClienteForm::camposDelCliente(),
    );

    expect($nombres)->toBe(['nombre', 'direccion', 'telefono', 'nombre_empleado']);
});

test('un empleado también puede dar de alta el cliente desde ahí', function () {
    // El botón se dibuja según `ClientePolicy::create`, que hoy es el mismo permiso que
    // ver clientes: admin y empleado. El día que se recorte, el botón desaparece en vez
    // de contestar 403.
    $this->actingAs(usuarioCon(Rol::EMPLEADO));

    Livewire::test(CreateUser::class)
        ->fillForm(['rol_id' => idDelRol(Rol::CLIENTE_API)])
        ->assertFormComponentActionVisible('cliente_asignado_id', 'createOption');
});
