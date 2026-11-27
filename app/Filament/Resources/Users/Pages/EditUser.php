<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Actions\EmitirCredencial;
use App\Filament\Resources\Users\UserResource;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Acá además de en el listado: es la pantalla donde se ven las credenciales
            // que ya tiene, así que es donde uno va a querer rotarlas.
            EmitirCredencial::make(),
            DeleteAction::make(),
            ForceDeleteAction::make(),
            RestoreAction::make(),
        ];
    }
}
