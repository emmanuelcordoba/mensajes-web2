<?php

namespace App\Notifications;

use App\Models\User;
use App\Support\InvitacionDeCuenta;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * El correo que recibe alguien a quien le crearon una cuenta del panel.
 *
 * Lleva el enlace con el que elige su contraseña. El enlace lo arma
 * `App\Support\InvitacionDeCuenta`, que es donde está explicado por qué es una URL
 * firmada y no un token en una tabla.
 *
 * ⚠️ Va a la cola —`ShouldQueue`— y no en medio del pedido. El alta de una cuenta no
 * puede quedar colgada esperando a un servidor de correo, ni fallar porque ése esté
 * caído: la cuenta se crea igual y el correo se reintenta. `QUEUE_CONNECTION=database`,
 * así que hace falta que el worker esté corriendo para que salga.
 *
 * ⚠️ El texto está escrito a mano y no sale del castellano de Laravel, porque Laravel no
 * trae idiomas adentro. Las cuatro frases que pone la plantilla —«Hola:», «Saludos,»— sí
 * vienen de `lang/es.json`.
 */
class InvitacionParaElegirContrasena extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected string $url) {}

    /**
     * @return array<int, string>
     */
    public function via(User $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Te crearon una cuenta en '.config('app.name'))
            ->greeting('Hola, '.$notifiable->name.':')
            ->line('Te crearon una cuenta para entrar al panel de '.config('app.name').'.')
            ->line('Falta una sola cosa: elegir tu contraseña. El botón te lleva a hacerlo.')
            ->action('Elegir mi contraseña', $this->url)
            ->line('El enlace vence en '.InvitacionDeCuenta::VIGENCIA_EN_HORAS.' horas y sirve una sola vez. Si se te pasa, pedile a quien te creó la cuenta que te lo reenvíe.')
            // ⚠️ Nadie puede «desactivar» una cuenta desde el correo, así que el aviso no
            // ofrece un botón: dice a quién avisar. Un enlace de baja en un correo es lo
            // que convierte un buzón ajeno en una forma de borrar cuentas.
            ->line('Si no esperabas este correo, avisale a quien administra el sistema y no uses el enlace.')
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
