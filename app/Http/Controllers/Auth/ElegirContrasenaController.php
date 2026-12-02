<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\InvitacionDeCuenta;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * La pantalla donde alguien a quien le crearon una cuenta elige su contraseña.
 *
 * Es el otro extremo del correo que manda `App\Support\InvitacionDeCuenta`, que es donde
 * está explicado por qué el enlace es una URL firmada.
 *
 * ⚠️ **Las dos rutas comparten path, y eso no es casualidad.** `URL::temporarySignedRoute`
 * firma la URL —path y query—, no el método, así que el formulario puede publicar contra
 * la MISMA dirección que se abrió y la firma sigue valiendo. Si fueran dos paths
 * distintos haría falta una segunda firma, y renovarla en cada carga sería una forma de
 * estirar la vigencia recargando la página.
 *
 * Quién puede llegar acá no lo decide una política: lo decide la firma. Es una ruta
 * pública a propósito —quien recibió el correo todavía no puede entrar—, y lo que la
 * protege es el middleware `signed`, que comprueba la firma y el vencimiento antes de que
 * este controlador corra.
 */
class ElegirContrasenaController extends Controller
{
    public function mostrar(Request $peticion, User $usuario): Response
    {
        $this->comprobarQueElEnlaceSigueSirviendo($peticion, $usuario);

        return Inertia::render('auth/elegir-contrasena', [
            'nombre' => $usuario->name,
            'email' => $usuario->email,
            // La misma dirección firmada que se abrió, para que el formulario publique
            // ahí. Ver el encabezado de la clase.
            'url' => $peticion->fullUrl(),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]);
    }

    public function guardar(Request $peticion, User $usuario): RedirectResponse
    {
        $this->comprobarQueElEnlaceSigueSirviendo($peticion, $usuario);

        Validator::make($peticion->all(), [
            'password' => ['required', 'string', Password::default(), 'confirmed'],
        ])->validate();

        $usuario->forceFill([
            'password' => $peticion->string('password')->value(),

            /*
            | ⚠️ **Y acá queda verificado el correo**, que es la mitad del sentido de hacer
            | el alta así. Para llegar a esta línea hubo que abrir un enlace que salió por
            | correo a esa casilla y que está firmado con `APP_KEY`: es exactamente la
            | prueba que pide el circuito de verificación de Laravel, así que pedirle
            | después que confirme el mismo correo sería pedir dos veces lo mismo.
            |
            | Sólo si no estaba verificado ya: un reenvío no tiene que mover una fecha que
            | ya es cierta.
            */
            'email_verified_at' => $usuario->email_verified_at ?? now(),
        ])->save();

        // El mismo evento que dispara «olvidé mi contraseña». Lo escucha quien tenga que
        // escucharlo —hoy nadie—, y cuesta nada que esto no sea un camino aparte.
        event(new PasswordReset($usuario));

        /*
        | No queda logueada: va a la pantalla de ingreso a escribir lo que acaba de elegir.
        |
        | Es a propósito. Entrar sola convertiría el enlace del correo en una sesión
        | abierta, y la primera cosa que conviene que pase con una contraseña nueva es que
        | quien la eligió la escriba una vez.
        */
        return to_route('login')
            ->with('status', 'Tu contraseña quedó lista. Entrá con ella.');
    }

    /**
     * Las dos comprobaciones que la firma no hace.
     *
     * La firma y el vencimiento los valida el middleware `signed`. Faltan dos cosas que
     * dependen del estado de la cuenta, y están acá porque las necesitan los dos métodos:
     *
     * - Que el email siga siendo el que tenía la cuenta cuando salió el correo. Sin esto,
     *   un enlace que ya salió seguiría sirviendo después de que alguien corrigiera la
     *   casilla a otra persona.
     * - Que la cuenta siga sin contraseña. Es lo que vuelve al enlace de un solo uso sin
     *   guardar nada: en cuanto hay contraseña, el mismo enlace deja de abrir. Quien ya
     *   tiene una y la perdió usa «olvidé mi contraseña».
     */
    protected function comprobarQueElEnlaceSigueSirviendo(Request $peticion, User $usuario): void
    {
        abort_unless(
            hash_equals(
                InvitacionDeCuenta::firmaDelEmail($usuario),
                // Viaja en la query, no en el path: `temporarySignedRoute` pone ahí todo
                // parámetro que la ruta no declare. Va firmado igual —la firma cubre la
                // query entera—, así que no se puede cambiar desde afuera.
                (string) $peticion->query('firma_del_email'),
            ),
            403,
            'Este enlace quedó viejo porque cambió el email de la cuenta. Pedí uno nuevo.',
        );

        abort_unless(
            $usuario->esperaContrasena(),
            403,
            'Esta cuenta ya tiene una contraseña. Si no la recordás, usá «Olvidé mi contraseña».',
        );
    }
}
