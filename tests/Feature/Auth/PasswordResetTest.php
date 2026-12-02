<?php

use App\Models\User;
use App\Notifications\RecuperarContrasena;
use Illuminate\Support\Facades\Notification;
use Laravel\Fortify\Features;

/*
| ⚠️ La notificación es la nuestra —`App\Notifications\RecuperarContrasena`— y no la de
| Laravel, porque la de Laravel arma sus frases con `Lang::get()` sobre el texto inglés y
| el correo salía en inglés. La engancha `User::sendPasswordResetNotification()`. Si
| alguien saca ese método, estos tests fallan, que es lo que se quiere: el correo volvería
| al inglés sin que nada más se rompiera.
*/

beforeEach(function () {
    $this->skipUnlessFortifyHas(Features::resetPasswords());
});

test('reset password link screen can be rendered', function () {
    $response = $this->get(route('password.request'));

    $response->assertOk();
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, RecuperarContrasena::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, RecuperarContrasena::class, function ($notification) {
        $response = $this->get(route('password.reset', $notification->token));

        $response->assertOk();

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post(route('password.email'), ['email' => $user->email]);

    Notification::assertSentTo($user, RecuperarContrasena::class, function ($notification) use ($user) {
        $response = $this->post(route('password.update'), [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('password cannot be reset with invalid token', function () {
    $user = User::factory()->create();

    $response = $this->post(route('password.update'), [
        'token' => 'invalid-token',
        'email' => $user->email,
        'password' => 'newpassword123',
        'password_confirmation' => 'newpassword123',
    ]);

    $response->assertSessionHasErrors('email');
});

test('the email, and the screens around it, are in Spanish', function () {
    /*
    | ⚠️ Es el centinela del idioma, y hace falta porque el inglés no falla: si la
    | notificación volviera a ser la de Laravel, o si `lang/es.json` desapareciera, el
    | correo saldría en inglés y ningún otro test lo notaría.
    |
    | Las frases de acá vienen de dos lugares distintos a propósito: «Recibimos un pedido»
    | la escribe la notificación, y «Hola:» y «Saludos,» las pone la plantilla de Laravel y
    | sólo están en castellano por `lang/es.json`.
    */
    $usuario = User::factory()->create();

    $correo = (new RecuperarContrasena('un-token'))->toMail($usuario);
    $renderizado = (string) $correo->render();

    expect($correo->subject)->toContain('Cambiar tu contraseña')
        ->and($renderizado)->toContain('Recibimos un pedido para cambiar la contraseña')
        ->and($renderizado)->toContain('Cambiar mi contraseña')
        // El plazo sale de config/auth.php y no de un número escrito a mano.
        ->and($renderizado)->toContain((string) config('auth.passwords.users.expire'))
        ->and($renderizado)->toContain('Hola:')
        ->and($renderizado)->toContain('Saludos,')
        // Y nada de lo que pone la plantilla en inglés.
        ->and($renderizado)->not->toContain('Hello!')
        ->and($renderizado)->not->toContain('Regards')
        ->and($renderizado)->not->toContain('having trouble clicking');
});

test('what the password broker answers is in Spanish too', function () {
    // ⚠️ Son los cinco textos de `lang/es/passwords.php`, que es su propio archivo y que
    // tampoco viene con Laravel. Sin él la pantalla contesta «We have emailed your
    // password reset link.».
    Notification::fake();

    $usuario = User::factory()->create();

    $this->post(route('password.email'), ['email' => $usuario->email])
        ->assertSessionHas('status', trans('passwords.sent'));

    expect(trans('passwords.sent'))->toContain('le mandamos el enlace')
        ->and(trans('passwords.token'))->toBe('Ese enlace ya no sirve. Pedí uno nuevo.')
        /*
        | ⚠️ Y `user` dice lo MISMO que `sent`, a propósito: Fortify devuelve tal cual la
        | respuesta del gestor, así que con el texto de Laravel el formulario público
        | contestaría «We can't find a user with that email address.» y quedaría diciendo
        | qué cuentas existen. Es la misma decisión que `auth.failed`.
        */
        ->and(trans('passwords.user'))->toBe(trans('passwords.sent'));
});
