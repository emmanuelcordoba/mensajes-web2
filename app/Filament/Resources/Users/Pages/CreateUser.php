<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\InvitacionDeCuenta;
use Filament\Resources\Pages\CreateRecord;

/**
 * El alta de una cuenta desde /admin.
 *
 * ⚠️ **La cuenta nace sin contraseña y el correo es lo que la completa.** El formulario no
 * pide contraseña —ver `UserForm`—, así que sin este `afterCreate` quedaría una cuenta que
 * no puede entrar y nadie se enteraría. Es el mismo camino que `/panel/users`: las dos
 * pantallas dan de alta cuentas, las dos tienen que mandar el correo, y por eso el enlace
 * se arma en un solo lugar.
 *
 * El aviso va a la cola, así que el alta no espera al servidor de correo ni falla si está
 * caído. El precio es que acá no se puede saber si llegó: el reenvío está en `EditUser`.
 */
class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    protected function afterCreate(): void
    {
        $cuenta = $this->record;

        if ($cuenta instanceof User) {
            InvitacionDeCuenta::enviar($cuenta);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        $cuenta = $this->record;

        if (! $cuenta instanceof User) {
            return 'Cuenta creada.';
        }

        return 'Cuenta creada. Le mandamos un correo a '.$cuenta->email
            .' para que elija su contraseña.';
    }
}
