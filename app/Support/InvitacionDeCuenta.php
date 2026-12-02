<?php

namespace App\Support;

use App\Http\Controllers\Auth\ElegirContrasenaController;
use App\Models\User;
use App\Notifications\InvitacionParaElegirContrasena;
use Illuminate\Support\Facades\URL;

/**
 * El enlace con el que alguien a quien le crearon una cuenta elige su contraseña.
 *
 * Es el alta de una cuenta del panel: quien la crea completa nombre, email y rol, y no
 * elige la contraseña de otra persona. El sistema manda un correo con un enlace, y la
 * contraseña la escribe quien va a usarla. De paso queda comprobado que el email existe y
 * que es de quien dijeron que era: nadie recibe el enlace si no tiene esa casilla.
 *
 * ⚠️ **Es una URL firmada y no un token en una tabla, a propósito.** La tentación es usar
 * el mecanismo de «olvidé mi contraseña», que ya existe, pero `password_reset_tokens`
 * tiene una fila por email: una invitación y un pedido de recuperación se pisarían entre
 * sí, y además comparten la vigencia de `config/auth.php` —60 minutos—, que para una
 * invitación es poco. Una URL firmada no necesita tabla, no se pisa con nada y lleva su
 * propio vencimiento adentro. La firma la hace `APP_KEY`: no se puede fabricar desde
 * afuera.
 *
 * Lo que el enlace permite es elegir la contraseña de UNA cuenta, y sólo mientras esa
 * cuenta no tenga ninguna:
 *
 * - `firma_del_email` es el SHA-1 del email, así que cambiarle el email a la cuenta
 *   invalida los enlaces que ya salieron. Si no estuviera, un enlace viejo seguiría
 *   sirviendo después de que alguien corrigiera la casilla a otra persona.
 * - El controlador exige `password IS NULL`. Eso lo vuelve de un solo uso sin guardar
 *   nada: en cuanto la contraseña queda escrita, el mismo enlace deja de servir. Quien ya
 *   tiene contraseña y la perdió usa «olvidé mi contraseña», que es lo que corresponde.
 *
 * @see ElegirContrasenaController
 */
class InvitacionDeCuenta
{
    /**
     * Cuánto vive el enlace.
     *
     * 48 horas: alcanza para que alguien lo abra al otro día y no deja el enlace vivo una
     * semana en una casilla que puede ser compartida. El de «olvidé mi contraseña» sigue
     * en 60 minutos —`config/auth.php`— y está bien que sean distintos: son dos cosas
     * distintas. Vencido, se reenvía desde la pantalla de la cuenta.
     */
    public const VIGENCIA_EN_HORAS = 48;

    /** El enlace firmado para esa cuenta. */
    public static function url(User $usuario): string
    {
        return URL::temporarySignedRoute(
            'invitacion.elegir',
            now()->addHours(self::VIGENCIA_EN_HORAS),
            [
                'usuario' => $usuario->getKey(),
                'firma_del_email' => self::firmaDelEmail($usuario),
            ],
        );
    }

    /** Manda el correo con el enlace. */
    public static function enviar(User $usuario): void
    {
        $usuario->notify(new InvitacionParaElegirContrasena(self::url($usuario)));
    }

    /**
     * Si esa cuenta todavía está esperando que alguien le elija una contraseña.
     *
     * `users.password` es nullable, así que una cuenta recién creada no tiene hash y no
     * puede entrar por contraseña: `Hash::check()` contra una cadena vacía devuelve false
     * sin siquiera comparar. Es la misma pregunta que hace el controlador para que el
     * enlace sea de un solo uso, y está una sola vez para que no puedan discrepar.
     */
    public static function esperando(User $usuario): bool
    {
        return $usuario->password === null || $usuario->password === '';
    }

    /**
     * El SHA-1 del email, que viaja en el enlace.
     *
     * Es la misma técnica que usa Laravel para verificar un correo: no hace falta que sea
     * secreto —el enlace entero va firmado— sino que ate el enlace al email que tenía la
     * cuenta cuando se mandó.
     */
    public static function firmaDelEmail(User $usuario): string
    {
        return sha1($usuario->email);
    }
}
