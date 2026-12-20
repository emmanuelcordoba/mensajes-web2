<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Actions\BorrarDefinitivamente;
use App\Filament\Resources\Users\Actions\EmitirCredencial;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\InvitacionDeCuenta;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->reenviarLaInvitacion(),
            // Acá además de en el listado: es la pantalla donde se ven las credenciales
            // que ya tiene, así que es donde uno va a querer rotarlas.
            EmitirCredencial::make(),
            DeleteAction::make(),
            /*
            | ⚠️ La misma acción que el listado, y no el `ForceDeleteAction` pelado que
            | estaba acá. La policy ya lo cubría —`UserPolicy::forceDelete()` existe—, así
            | que no reventaba; lo que faltaba era la advertencia que enumera lo que
            | desaparece. Dos pantallas, una sola advertencia.
            */
            BorrarDefinitivamente::make(),
            RestoreAction::make(),
        ];
    }

    /**
     * Vuelve a mandar el correo con el que la cuenta elige su contraseña.
     *
     * Hace falta porque el enlace vence a las 48 horas y porque un correo se pierde.
     *
     * ⚠️ El botón aparece SÓLO mientras la cuenta no tiene contraseña, que es lo único que
     * ese enlace puede resolver: una vez que la tiene, el controlador de la invitación lo
     * rechaza, así que ofrecerlo sería mandar un correo que no sirve. Quien ya tiene
     * contraseña y la perdió usa «olvidé mi contraseña», o se le escribe una desde el
     * formulario de acá.
     */
    protected function reenviarLaInvitacion(): Action
    {
        return Action::make('reenviar_invitacion')
            ->label('Reenviar el correo de contraseña')
            ->icon('heroicon-o-envelope')
            ->color('gray')
            ->visible(function (): bool {
                $cuenta = $this->record;

                return $cuenta instanceof User && $cuenta->esperaContrasena();
            })
            ->requiresConfirmation()
            ->modalHeading('Reenviar el correo')
            ->modalDescription(function (): string {
                $cuenta = $this->record;
                $email = $cuenta instanceof User ? $cuenta->email : 'la cuenta';

                // ⚠️ No dice que el enlace anterior deje de servir, porque no deja: la
                // firma no se guarda en ninguna parte, así que los enlaces que ya salieron
                // siguen valiendo hasta que venzan. Lo que los corta a todos es que
                // alguien elija la contraseña, o que se le cambie el email a la cuenta.
                return 'Le mandamos a '.$email.' un enlace para elegir su contraseña, '
                    .'que vence en '.InvitacionDeCuenta::VIGENCIA_EN_HORAS.' horas.';
            })
            ->modalSubmitActionLabel('Mandarlo')
            ->action(function (): void {
                $cuenta = $this->record;

                if (! $cuenta instanceof User) {
                    return;
                }

                InvitacionDeCuenta::enviar($cuenta);

                Notification::make()
                    ->success()
                    ->title('Correo reenviado a '.$cuenta->email.'.')
                    ->send();
            });
    }
}
