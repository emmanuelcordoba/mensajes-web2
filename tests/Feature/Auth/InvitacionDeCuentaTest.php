<?php

use App\Models\Rol;
use App\Notifications\InvitacionParaElegirContrasena;
use App\Support\InvitacionDeCuenta;

/*
| El correo que recibe alguien a quien le crearon una cuenta.
|
| El circuito completo —que el alta lo manda, que el enlace pone la contraseña, que
| verifica el correo y que después no abre más— está en `tests/Feature/Panel/UserTest.php`,
| al lado de la pantalla que lo dispara. Acá está el contenido del correo, que es lo que
| una persona lee y lo único que no se puede comprobar mirando la base.
*/

test('the email says what it has to say, in Spanish, and carries the signed link', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);
    $cuenta->forceFill(['name' => 'Paula', 'password' => null])->save();

    $enlace = InvitacionDeCuenta::url($cuenta);
    $correo = (new InvitacionParaElegirContrasena($enlace))->toMail($cuenta);
    $renderizado = (string) $correo->render();

    expect($correo->subject)->toContain('Te crearon una cuenta')
        ->and($renderizado)->toContain('Hola, Paula:')
        ->and($renderizado)->toContain('Elegir mi contraseña')
        // El plazo sale de la constante y no de un número escrito a mano: si alguien lo
        // cambia, el correo lo dice bien sin que haya que acordarse de venir.
        ->and($renderizado)->toContain((string) InvitacionDeCuenta::VIGENCIA_EN_HORAS.' horas')
        // Y avisa a quién hablarle si el correo no lo esperaba, sin ofrecerle un botón:
        // un enlace de baja en un correo convierte un buzón ajeno en una forma de borrar
        // cuentas.
        ->and($renderizado)->toContain('Si no esperabas este correo');

    /*
    | ⚠️ Lo que más importa del correo: que el enlace que viaja sea el firmado. Un enlace
    | sin firma lo rechaza el middleware, así que el correo llegaría y no abriría nada, y
    | ningún test de la pantalla lo notaría porque todos arman el enlace por su cuenta.
    */
    expect($renderizado)->toContain('signature=')
        ->and($renderizado)->toContain('expires=');

    // Las frases que pone la plantilla de Laravel, que están en castellano sólo por
    // lang/es.json: sin ese archivo el correo sale medio en inglés.
    expect($renderizado)->not->toContain('Hello!')
        ->and($renderizado)->not->toContain('Regards')
        ->and($renderizado)->not->toContain('having trouble clicking');
});

test('the link carries the account and the fingerprint of its email', function () {
    $cuenta = usuarioCon(Rol::EMPLEADO);

    $enlace = InvitacionDeCuenta::url($cuenta);

    expect($enlace)->toContain('/invitacion/'.$cuenta->id)
        // ⚠️ La huella del email ata el enlace a la casilla que tenía la cuenta cuando
        // salió. Sin ella, un enlace viejo seguiría abriendo la cuenta después de que
        // alguien corrigiera el email a otra persona. Que efectivamente la corte está
        // comprobado en tests/Feature/Panel/UserTest.php.
        ->and($enlace)->toContain('firma_del_email='.sha1($cuenta->email));
});
