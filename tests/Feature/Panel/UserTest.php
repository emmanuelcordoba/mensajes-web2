<?php

use App\Http\Requests\Panel\GuardarUsuarioRequest;
use App\Models\Cliente;
use App\Models\Rol;
use App\Models\User;
use App\Notifications\InvitacionParaElegirContrasena;
use App\Support\InvitacionDeCuenta;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;

/*
| La pantalla de Usuarios de /panel.
|
| Es la del menú lateral viejo. Las reglas que tiene que sostener son tres, y las tres
| tienen número: la cuenta de un admin sólo la toca otro admin (SEC-9), sólo un admin
| nombra a otro admin (SEC-4), y el código de verificación no sale de la base (SEC-10).
*/

function idDelRolDelPanel(string $rol): int
{
    return Rol::query()
        ->firstOrCreate(['rol' => $rol], ['display_rol' => ucfirst($rol)])
        ->id;
}

test('the listing shows the panel accounts and not the ones from the apps', function () {
    $empleado = usuarioCon(Rol::EMPLEADO);
    $delApp = usuarioCon(Rol::CLIENTE_APP);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users')
        ->assertSuccessful()
        ->assertInertia(fn ($pagina) => $pagina
            ->component('users/index')
            ->where('usuarios.total', 2) // el admin que mira y el empleado
        );

    expect(User::query()->whereKey($delApp->id)->exists())->toBeTrue();
    expect($empleado->exists)->toBeTrue();
});

test('the verification code never leaves the server', function () {
    // ⚠️ SEC-10: con ese código se le cambia la contraseña a cualquiera. Viajaba en todo
    // JSON que incluyera un usuario.
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['codigo_de_verificacion' => 483927])->save();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users')
        ->assertSuccessful()
        ->assertDontSee('483927')
        ->assertDontSee('codigo_de_verificacion');
});

test('a shop cannot reach the screen at all', function () {
    $this->actingAs(usuarioCon(Rol::RESTRINGIDO))
        ->get('/panel/users')
        ->assertForbidden();
});

test('an employee cannot edit the account of an administrator', function () {
    // ⚠️ SEC-9. Con su contraseña o su email, un empleado se volvía administrador.
    $admin = usuarioCon(Rol::ADMIN);

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get("/panel/users/{$admin->id}/edit")
        ->assertForbidden();
});

test('an employee cannot name an administrator', function () {
    // ⚠️ SEC-4. La regla está en el validador, y el formulario además no ofrece el rol.
    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->post('/panel/users', [
            'name' => 'Intruso',
            'email' => 'intruso@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::ADMIN),
        ])
        ->assertSessionHasErrors('rol_id');

    expect(User::query()->where('email', 'intruso@mensajes.test')->exists())->toBeFalse();
});

test('the form offers the admin role only to whoever could assign it', function () {
    // Ofrecer una opción que después se niega es el botón que siempre falla. El validador
    // la rechaza igual (SEC-4); esto es para que no haya que llegar hasta ahí.
    //
    // ⚠️ El rol se crea ANTES de las dos comprobaciones a propósito. La primera versión
    // de este test buscaba el nombre de producción, «Administrador», que en la base de
    // pruebas no existe —`usuarioCon()` lo crea como «Admin»—, así que el caso negativo
    // pasaba porque el rol no estaba, no porque estuviera filtrado. Pasar por la razón
    // equivocada es peor que fallar.
    $admin = Rol::query()->firstOrCreate(
        ['rol' => Rol::ADMIN],
        ['display_rol' => 'Administrador'],
    );

    $ofrecidos = function ($pagina) {
        return collect($pagina->toArray()['props']['roles'])->pluck('nombre');
    };

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel/users/create')
        ->assertSuccessful()
        ->assertInertia(function ($pagina) use ($ofrecidos, $admin) {
            $pagina->component('users/create');

            expect($ofrecidos($pagina))->not->toContain($admin->display_rol)
                // Y sí le ofrece los otros: si la lista viniera vacía, el test de arriba
                // pasaría solo.
                ->and($ofrecidos($pagina))->not->toBeEmpty();
        });

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users/create')
        ->assertInertia(function ($pagina) use ($ofrecidos, $admin) {
            expect($ofrecidos($pagina))->toContain($admin->display_rol);
        });
});

test('a new account is stored without a password, and gets the email to choose one', function () {
    Notification::fake();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'Paula',
            // Con mayúsculas y espacios a propósito.
            'email' => '  Paula@Mensajes.Test  ',
            'rol_id' => idDelRolDelPanel(Rol::EMPLEADO),
        ])
        ->assertRedirect('/panel/users');

    $creada = User::query()->where('name', 'Paula')->sole();

    expect($creada->email)->toBe('paula@mensajes.test')
        // ⚠️ Nace SIN contraseña: la elige quien la va a usar, desde el enlace del
        // correo. Y una cuenta así no puede entrar, lo que el test de abajo comprueba.
        ->and($creada->password)->toBeNull()
        ->and($creada->esperaContrasena())->toBeTrue();

    Notification::assertSentTo($creada, InvitacionParaElegirContrasena::class);
});

test('an account without a password cannot log in', function () {
    // El otro lado de lo de arriba: que no haya contraseña no es sólo que falte un dato.
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['password' => null])->save();

    $this->post('/login', [
        'email' => $cuenta->email,
        // Lo que escribiría alguien probando: la cadena vacía, que es lo que «no tiene
        // contraseña» parece desde afuera.
        'password' => '',
    ])->assertSessionHasErrors('password');

    expect(auth()->check())->toBeFalse();
});

test('the panel cannot choose the password of a new account even by adding the field', function () {
    /*
    | ⚠️ El formulario ya no muestra los campos, pero eso no es una regla: un POST a mano
    | los puede traer igual. El validador los PROHÍBE en el alta, así que el intento
    | termina en un error y no en una cuenta con una contraseña que eligió otra persona.
    | Es la misma forma de SEC-4: una regla que no está no es una regla que prohíbe.
    */
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'Paula',
            'email' => 'paula@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::EMPLEADO),
            'password' => 'la-que-le-elijo-yo',
            'password_confirmation' => 'la-que-le-elijo-yo',
        ])
        ->assertSessionHasErrors('password');

    expect(User::query()->where('email', 'paula@mensajes.test')->exists())->toBeFalse();
});

test('the link from the email sets the password, verifies the mailbox, and then stops working', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['password' => null, 'email_verified_at' => null])->save();

    $enlace = InvitacionDeCuenta::url($cuenta);

    $this->get($enlace)
        ->assertSuccessful()
        ->assertInertia(fn ($pagina) => $pagina->component('auth/elegir-contrasena'));

    $this->post($enlace, [
        'password' => 'ocho-y-algo',
        'password_confirmation' => 'ocho-y-algo',
    ])->assertRedirect('/login');

    $cuenta->refresh();

    expect(Hash::check('ocho-y-algo', $cuenta->password))->toBeTrue()
        // ⚠️ Y el correo queda verificado acá: para llegar hubo que abrir un enlace que
        // salió a esa casilla. Es la mitad del sentido de dar de alta así.
        ->and($cuenta->email_verified_at)->not->toBeNull();

    // Y el enlace es de un solo uso, sin guardar nada: lo corta que ya haya contraseña.
    $this->get($enlace)->assertForbidden();
    $this->post($enlace, [
        'password' => 'otra-distinta',
        'password_confirmation' => 'otra-distinta',
    ])->assertForbidden();

    expect(Hash::check('ocho-y-algo', $cuenta->refresh()->password))->toBeTrue();
});

test('a link that was not signed, or that expired, or whose email changed, opens nothing', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['password' => null])->save();

    // Sin firma: es lo que pasaría si alguien armara la URL a mano.
    $this->get('/invitacion/'.$cuenta->id)->assertForbidden();

    // Vencido. 48 horas es la vigencia; a las 49 ya no sirve.
    $enlace = InvitacionDeCuenta::url($cuenta);
    $this->travel(InvitacionDeCuenta::VIGENCIA_EN_HORAS + 1)->hours();
    $this->get($enlace)->assertForbidden();
    $this->travelBack();

    // Y si alguien le corrige el email a la cuenta, los enlaces que ya salieron mueren:
    // si no, un enlace viejo seguiría abriendo la cuenta de otra persona.
    $enlace = InvitacionDeCuenta::url($cuenta);
    $cuenta->forceFill(['email' => 'otra@mensajes.test'])->save();
    $this->get($enlace)->assertForbidden();
});

test('the email can be sent again while the account still has no password', function () {
    Notification::fake();

    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['password' => null])->save();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post("/panel/users/{$cuenta->id}/invitacion")
        ->assertRedirect();

    Notification::assertSentTo($cuenta, InvitacionParaElegirContrasena::class);

    // Una vez que eligió la contraseña, ese correo no resolvería nada: el enlace no
    // abriría. El camino pasa a ser «olvidé mi contraseña».
    $cuenta->forceFill(['password' => 'ya-tiene-una'])->save();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post("/panel/users/{$cuenta->id}/invitacion")
        ->assertForbidden();

    // Y no lo manda quien no puede editar la cuenta: mandar un enlace para entrar a una
    // cuenta no puede pedir menos que editarla. SEC-9.
    $admin = usuarioCon(Rol::ADMIN);
    $admin->forceFill(['password' => null])->save();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->post("/panel/users/{$admin->id}/invitacion")
        ->assertForbidden();
});

test('an administrator can still write a password by hand when editing', function () {
    // Hace falta para cuando alguien perdió el acceso y no puede recibir el correo.
    $cuenta = usuarioCon(Rol::EMPLEADO);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => $cuenta->name,
            'email' => $cuenta->email,
            'rol_id' => $cuenta->rol_id,
            'password' => 'ocho-o-mas',
            'password_confirmation' => 'ocho-o-mas',
        ])
        ->assertRedirect('/panel/users');

    expect(Hash::check('ocho-o-mas', $cuenta->refresh()->password))->toBeTrue();
});

test('a password shorter than eight characters is refused', function () {
    // La regla de todo el sistema, que el 2026-12-02 pasó de doce con símbolos a ocho a
    // secas. Ver App\Providers\AppServiceProvider.
    $cuenta = usuarioCon(Rol::EMPLEADO);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => $cuenta->name,
            'email' => $cuenta->email,
            'rol_id' => $cuenta->rol_id,
            'password' => 'siete12',
            'password_confirmation' => 'siete12',
        ])
        ->assertSessionHasErrors('password');

    // Y ocho entra, sin pedir mayúsculas, ni números, ni símbolos: eso es lo que cambió.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => $cuenta->name,
            'email' => $cuenta->email,
            'rol_id' => $cuenta->rol_id,
            'password' => 'ochochar',
            'password_confirmation' => 'ochochar',
        ])
        ->assertSessionHasNoErrors();

    expect(Hash::check('ochochar', $cuenta->refresh()->password))->toBeTrue();
});

test('the validation messages come back in Spanish', function () {
    // ⚠️ `APP_LOCALE=es` no alcanza: Laravel no trae los idiomas adentro, y una clave que
    // no esté en lang/es/validation.php cae al inglés sola. Esto es el centinela de que el
    // archivo sigue completo, no de una pantalla.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => '',
            'email' => 'no-es-un-email',
            'rol_id' => '',
        ])
        ->assertSessionHasErrors([
            'name' => 'Hace falta completar el nombre.',
            'email' => 'Eso no parece un email.',
            'rol_id' => 'Hace falta completar el rol.',
        ]);

    // Y la de largo, que es la que trajo el cambio de regla.
    $cuenta = usuarioCon(Rol::EMPLEADO);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => $cuenta->name,
            'email' => $cuenta->email,
            'rol_id' => $cuenta->rol_id,
            'password' => 'corta',
            'password_confirmation' => 'corta',
        ])
        ->assertSessionHasErrors([
            'password' => 'La contraseña tiene que tener al menos 8 caracteres.',
        ]);
});

test('an email already taken by an account that was given up is refused', function () {
    // ⚠️ DATA-7: `users.email` es UNIQUE a secas, así que una cuenta dada de baja sigue
    // ocupando su email. Si la validación mirara sólo las vivas, esto pasaría el
    // formulario y reventaría contra el índice.
    $baja = usuarioCon(Rol::EMPLEADO);
    $baja->forceFill(['email' => 'ocupado@mensajes.test'])->save();
    $baja->delete();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'Otro',
            'email' => 'ocupado@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::EMPLEADO),
        ])
        ->assertSessionHasErrors('email');
});

test('editing without a new password leaves the old one alone', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $antes = $cuenta->password;

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => 'Nombre nuevo',
            'email' => $cuenta->email,
            'rol_id' => $cuenta->rol_id,
        ])
        ->assertRedirect('/panel/users');

    expect($cuenta->refresh()->name)->toBe('Nombre nuevo')
        ->and($cuenta->password)->toBe($antes);
});

test('a shop account needs a shop, and loses it when it stops being one', function () {
    $comercio = Cliente::factory()->create();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'El comercio',
            'email' => 'comercio@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::RESTRINGIDO),
        ])
        // Sin comercio no se puede: sin cliente no hay pertenencia que comprobar, y la
        // cuenta entraría al panel sin ver nada. Ver PANEL-6 y SEC-7.
        ->assertSessionHasErrors('cliente_asignado_id');

    $cuenta = usuarioCon(Rol::RESTRINGIDO, $comercio);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$cuenta->id}", [
            'name' => $cuenta->name,
            'email' => $cuenta->email,
            // Deja de ser comercio: el vínculo viejo no puede quedar colgado.
            'rol_id' => idDelRolDelPanel(Rol::EMPLEADO),
        ])
        ->assertRedirect('/panel/users');

    expect($cuenta->refresh()->cliente_asignado_id)->toBeNull();
});

test('an integration account cannot be saved without a client either', function () {
    /*
    | ⚠️ **Por un motivo distinto al del comercio, y ése es el punto de API 5/7.** En un
    | comercio el cliente dice QUÉ PEDIDOS VE; en una integración dice **a quién se le
    | factura** lo que ese tercero carga por la API. Sin cliente, sus pedidos no salen en
    | ningún reporte y no tienen a quién imputarse.
    */
    $cliente = Cliente::factory()->create();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'La integración',
            'email' => 'integracion@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::CLIENTE_API),
        ])
        ->assertSessionHasErrors('cliente_asignado_id');

    expect(User::query()->where('email', 'integracion@mensajes.test')->exists())->toBeFalse();

    // Y con cliente entra.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->post('/panel/users', [
            'name' => 'La integración',
            'email' => 'integracion@mensajes.test',
            'rol_id' => idDelRolDelPanel(Rol::CLIENTE_API),
            'cliente_asignado_id' => $cliente->id,
        ])
        ->assertRedirect('/panel/users');

    expect(User::query()->where('email', 'integracion@mensajes.test')->sole()->cliente_asignado_id)
        ->toBe($cliente->id);
});

test('only an administrator gives an account up, and never their own', function () {
    $otro = usuarioCon(Rol::EMPLEADO);

    // Un empleado no borra, aunque el listado viejo le dibujaba el botón igual.
    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->delete("/panel/users/{$otro->id}")
        ->assertForbidden();

    $admin = usuarioCon(Rol::ADMIN);

    // Nadie se borra a sí mismo: el siguiente clic sería contra una cuenta que ya no
    // entra. El sistema viejo no lo impedía.
    $this->actingAs($admin)
        ->delete("/panel/users/{$admin->id}")
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete("/panel/users/{$otro->id}")
        ->assertRedirect('/panel/users');

    expect($otro->refresh()->trashed())->toBeTrue();
});

test('the listing offers exactly the buttons the policy would allow', function () {
    // Una regla, dos lectores: el listado pregunta lo mismo que el controlador aplica.
    $admin = usuarioCon(Rol::ADMIN);
    $empleado = usuarioCon(Rol::EMPLEADO);

    $this->actingAs($empleado)
        ->get('/panel/users')
        ->assertInertia(function ($pagina) use ($admin, $empleado) {
            $filas = collect($pagina->toArray()['props']['usuarios']['data'])->keyBy('id');

            // Sobre la cuenta del admin, un empleado no puede nada.
            expect($filas[$admin->id]['puede_editarse'])->toBeFalse()
                ->and($filas[$admin->id]['puede_borrarse'])->toBeFalse()
                // Sobre la suya puede editar, pero no darse de baja.
                ->and($filas[$empleado->id]['puede_editarse'])->toBeTrue()
                ->and($filas[$empleado->id]['puede_borrarse'])->toBeFalse();
        });
});

test('looking a shop up by text does not drag in the one numbered zero', function () {
    // ⚠️ Lo encontró abrir la pantalla: buscar «farmacia» traía además al cliente número
    // 0, que es un banco, porque la consulta comparaba `numero` con `(int) $buscado` y
    // `(int)` sobre un texto da 0. En una lista de la que se elige a quién le va a ver
    // los pedidos una cuenta, un resultado de más no es un detalle.
    $cero = Cliente::factory()->create(['numero' => 0, 'nombre' => 'Banco Nación']);
    $buscado = Cliente::factory()->create(['nombre' => 'Farmacia del Pueblo']);

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->getJson('/panel/users/comercios?q=farmacia')
        ->assertSuccessful()
        ->assertJsonCount(1)
        ->assertJsonFragment(['id' => $buscado->id]);

    // Y por número sigue funcionando.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->getJson('/panel/users/comercios?q=0')
        ->assertJsonFragment(['id' => $cero->id]);
});

test('a shop cannot look up the list of shops either', function () {
    $this->actingAs(usuarioCon(Rol::RESTRINGIDO))
        ->getJson('/panel/users/comercios?q=farmacia')
        ->assertForbidden();
});
test('a given-up account can be found with the filter, and not without it', function () {
    // ⚠️ Sin el filtro no se podía encontrar: la baja es lógica, así que la cuenta
    // desaparecía del listado y la única señal era que ya no estaba. Son 34 de las 64
    // cuentas del panel.
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();
    $enServicio = usuarioCon(Rol::EMPLEADO);

    $filas = function (string $url): array {
        $ids = [];

        $this->actingAs(usuarioCon(Rol::ADMIN))
            ->get($url)
            ->assertSuccessful()
            ->assertInertia(function ($pagina) use (&$ids) {
                $ids = collect($pagina->toArray()['props']['usuarios']['data'])->pluck('id')->all();
            });

        return $ids;
    };

    expect($filas('/panel/users'))
        ->toContain($enServicio->id)
        ->not->toContain($deBaja->id);

    expect($filas('/panel/users?estado=de_baja'))
        ->toContain($deBaja->id)
        ->not->toContain($enServicio->id);

    expect($filas('/panel/users?estado=todas'))
        ->toContain($deBaja->id)
        ->toContain($enServicio->id);
});

test('a filter nobody asked for falls back to the active ones instead of breaking', function () {
    // El filtro viaja en la URL: contestar un 500 a quien la escribió a mano sería peor
    // que mostrarle lo de siempre.
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users?estado=cualquier-cosa')
        ->assertSuccessful()
        ->assertInertia(fn ($pagina) => $pagina->where('filtros.estado', 'activas'));
});

test('on a given-up account the only thing offered is restoring it', function () {
    // ⚠️ Editar tiene que estar apagado, y no sólo porque no tenga sentido: el binding de
    // `users/{user}/edit` no lleva `withTrashed()`, así que ese botón llevaría a un 404.
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users?estado=de_baja')
        ->assertInertia(function ($pagina) use ($deBaja) {
            $fila = collect($pagina->toArray()['props']['usuarios']['data'])->firstWhere('id', $deBaja->id);

            expect($fila['puede_restaurarse'])->toBeTrue()
                ->and($fila['puede_editarse'])->toBeFalse()
                ->and($fila['puede_borrarse'])->toBeFalse()
                ->and($fila['baja'])->not->toBeNull();
        });

    // Y el 404 que el botón apagado evita.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get("/panel/users/{$deBaja->id}/edit")
        ->assertNotFound();
});

test('only an administrator restores an account, and never one that is in service', function () {
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    // Es la operación inversa de la baja, así que pide lo mismo.
    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->patch("/panel/users/{$deBaja->id}/restaurar")
        ->assertForbidden();

    expect($deBaja->refresh()->trashed())->toBeTrue();

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$deBaja->id}/restaurar")
        ->assertRedirect('/panel/users?estado=de_baja');

    expect($deBaja->refresh()->trashed())->toBeFalse();

    // Y una cuenta en servicio no se restaura: `restore()` no haría nada y el mensaje de
    // éxito mentiría.
    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->patch("/panel/users/{$deBaja->id}/restaurar")
        ->assertNotFound();
});

test('an employee sees the given-up accounts but cannot bring any back', function () {
    // Le sirve para saber por qué alguien no entra; devolverla a circulación no.
    $deBaja = usuarioCon(Rol::EMPLEADO);
    $deBaja->delete();

    $this->actingAs(usuarioCon(Rol::EMPLEADO))
        ->get('/panel/users?estado=de_baja')
        ->assertSuccessful()
        ->assertInertia(function ($pagina) use ($deBaja) {
            $fila = collect($pagina->toArray()['props']['usuarios']['data'])->firstWhere('id', $deBaja->id);

            expect($fila)->not->toBeNull()
                ->and($fila['puede_restaurarse'])->toBeFalse();
        });
});

test('the form is told which roles need a client, so it can draw the field', function () {
    /*
    | ⚠️ **ESTA ES LA FALLA DEL 2026-12-18, Y POR QUÉ LOS OTROS TESTS NO LA VIERON.** Crear
    | una cuenta de integración desde /panel no hacía nada: se apretaba Guardar y la
    | pantalla se quedaba en el alta, sin un solo mensaje.
    |
    | El validador exige el cliente para `restringido` **y** para `cliente_api`, y hay un
    | test que lo comprueba. Pero `roles()` marcaba `es_comercio` sólo en `restringido`, y
    | el formulario dibuja el campo del cliente según ese dato: en una integración el campo
    | no existía, el POST viajaba sin él, el validador lo rechazaba por obligatorio, y el
    | error volvía a un campo que no estaba en la pantalla.
    |
    | Los tests del alta posteaban directo, así que nunca pasaron por el formulario. Lo que
    | faltaba comprobar es justamente esto: que el servidor le diga al formulario lo mismo
    | que el validador va a exigir.
    */
    // ⚠️ En la base de tests los roles no existen hasta que alguien los crea:
    // `usuarioCon()` crea el suyo y nada más. Sin esto la lista llega con un solo rol y el
    // test pasa o falla por una razón que no es la suya.
    foreach (Rol::DEL_PANEL as $delPanel) {
        idDelRolDelPanel($delPanel);
    }

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users/create')
        ->assertSuccessful()
        ->assertInertia(function ($pagina) {
            $roles = collect($pagina->toArray()['props']['roles']);

            $necesitan = $roles->where('necesita_cliente', true)->pluck('nombre');

            // Los dos, y sólo los dos: es `Rol::NECESITAN_CLIENTE`.
            expect($necesitan)->toHaveCount(2);

            $integracion = $roles->firstWhere('nombre', ucfirst(Rol::CLIENTE_API));

            expect($integracion['necesita_cliente'])->toBeTrue()
                // Y que se sepa cuál es, porque la etiqueta del campo cambia: para un
                // comercio es qué pedidos ve, para una integración a quién se le factura.
                ->and($integracion['es_integracion'])->toBeTrue();
        });
});

test('every role the panel offers agrees with what the validator will demand', function () {
    // Una regla, tres lectores: el validador, el formulario de /admin y el de /panel. Si se
    // vuelven a separar, esto falla antes de que alguien aprete Guardar en vano.
    // ⚠️ En la base de tests los roles no existen hasta que alguien los crea:
    // `usuarioCon()` crea el suyo y nada más. Sin esto la lista llega con un solo rol y el
    // test pasa o falla por una razón que no es la suya.
    foreach (Rol::DEL_PANEL as $delPanel) {
        idDelRolDelPanel($delPanel);
    }

    $this->actingAs(usuarioCon(Rol::ADMIN))
        ->get('/panel/users/create')
        ->assertSuccessful()
        ->assertInertia(function ($pagina) {
            foreach ($pagina->toArray()['props']['roles'] as $rol) {
                $exigido = GuardarUsuarioRequest::create(
                    '/panel/users',
                    'POST',
                    ['rol_id' => $rol['id']],
                )->necesitaClienteAsignado();

                expect($rol['necesita_cliente'])->toBe(
                    $exigido,
                    'El rol '.$rol['nombre'].' no dice lo mismo en el formulario y en el validador.',
                );
            }
        });
});

test('the account form can create the client it needs, without leaving', function () {
    /*
    | ⚠️ **Sin esto era un callejón sin salida.** Una cuenta `cliente_api` o `restringido`
    | no se puede guardar sin cliente, y el buscador sólo encuentra los que ya existen: si
    | el cliente todavía no estaba cargado, había que irse a Clientes, darlo de alta y
    | volver a empezar el formulario desde cero. Es el mismo motivo por el que el alta de
    | pedidos tiene el alta rápida, y ahora las dos pantallas usan el mismo diálogo y el
    | mismo endpoint.
    |
    | Esto recorre el camino entero, que es lo que ninguna de las dos mitades prueba sola.
    */
    $admin = usuarioCon(Rol::ADMIN);

    $cliente = $this->actingAs($admin)
        ->postJson('/panel/clientes/rapido', [
            'nombre' => 'Integración nueva SRL',
            'direccion' => 'San Martín 1200',
            'telefono' => '3815551234',
        ])
        ->assertSuccessful()
        ->json();

    // El número lo pone la secuencia, no el formulario.
    expect($cliente['numero'])->toBeInt();

    $this->actingAs($admin)
        ->post('/panel/users', [
            'name' => 'La integración nueva',
            'email' => 'nueva@integracion.test',
            'rol_id' => idDelRolDelPanel(Rol::CLIENTE_API),
            'cliente_asignado_id' => $cliente['id'],
        ])
        ->assertRedirect('/panel/users');

    expect(User::query()->where('email', 'nueva@integracion.test')->sole()->cliente_asignado_id)
        ->toBe($cliente['id']);
});

test('the form is told whether a client can be created from it', function () {
    // La misma política que aplica `ClienteController::crearRapido()`: el botón no se
    // dibuja donde el endpoint iba a contestar 403.
    foreach ([Rol::ADMIN, Rol::EMPLEADO] as $rol) {
        $this->actingAs(usuarioCon($rol))
            ->get('/panel/users/create')
            ->assertSuccessful()
            ->assertInertia(fn ($pagina) => $pagina->where('puede_crear_cliente', true));
    }
});
