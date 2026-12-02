<?php

namespace App\Notifications;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * El correo de «olvidé mi contraseña».
 *
 * ⚠️ **Existe para que ese correo esté en castellano.** El de Laravel
 * —`Illuminate\Auth\Notifications\ResetPassword`— arma sus frases con `Lang::get()` sobre
 * el texto inglés, así que para traducirlo habría que poner en `lang/es.json` cinco
 * oraciones completas en inglés como claves, y una coma de diferencia con la versión del
 * framework deja el correo en inglés sin que nada falle. Escribirlo acá lo vuelve
 * explícito y se rompe en voz alta si cambia algo.
 *
 * Lo engancha `User::sendPasswordResetNotification()`.
 *
 * No confundir con `InvitacionParaElegirContrasena`, que es el alta de una cuenta nueva:
 * ése usa una URL firmada y dura 48 horas, éste usa el token del gestor de contraseñas y
 * dura lo que diga `config/auth.php` —60 minutos—.
 */
class RecuperarContrasena extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * El token es público, como en la notificación de Laravel que reemplaza: los tests lo
     * leen de la notificación para armar la URL sin tener que sacarla del correo.
     */
    public function __construct(public string $token) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        $minutos = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire');

        $url = url(route('password.reset', [
            'token' => $this->token,
            'email' => $notifiable->getEmailForPasswordReset(),
        ], false));

        return (new MailMessage)
            ->subject('Cambiar tu contraseña de '.config('app.name'))
            ->line('Recibimos un pedido para cambiar la contraseña de tu cuenta.')
            ->action('Cambiar mi contraseña', $url)
            ->line('El enlace vence en '.$minutos.' minutos.')
            ->line('Si no lo pediste, no hace falta que hagas nada: tu contraseña sigue siendo la misma.')
            ->salutation('Saludos,'."\n".config('app.name'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(User $notifiable): array
    {
        return [];
    }
}
