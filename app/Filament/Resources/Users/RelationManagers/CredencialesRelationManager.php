<?php

namespace App\Filament\Resources\Users\RelationManagers;

use App\Models\PersonalAccessToken;
use App\Models\User;
use App\Services\CredencialDeIntegracion;
use Filament\Actions\DeleteAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Las credenciales de API que tiene una cuenta de integración.
 *
 * ⚠️ **No se puede ver ninguna, y eso es lo correcto**: de un token sólo queda el hash. Lo que
 * esta pantalla contesta es otra cosa, y es lo que el operador necesita: cuántas hay, con qué
 * nombre, qué puede hacer cada una, **cuándo se usó por última vez** y **cuándo vence**.
 *
 * ⚠️ **El último uso y el vencimiento son la mitad del valor.** El token muere por inactividad
 * —180 días, ver `PersonalAccessToken`— y sin esta columna eso se descubre el día que el
 * tercero llama diciendo que dejó de andar. Y un «último uso» de hoy en una integración que
 * debería estar quieta es la única pista de que alguien más la está usando.
 *
 * Emitir no está acá sino en el listado y en la cabecera de la cuenta: necesita el servicio
 * —revocar antes de emitir, permisos obligatorios— y devuelve algo que hay que mostrar una vez.
 * Ver `EmitirCredencial`.
 */
class CredencialesRelationManager extends RelationManager
{
    protected static string $relationship = 'tokens';

    protected static ?string $title = 'Credenciales de API';

    protected static ?string $modelLabel = 'credencial';

    /**
     * ⚠️ Sólo para las cuentas de integración. Las demás también pueden tener tokens —los de
     * las dos apps—, y ésos no son de administrar desde acá: son la sesión de un teléfono.
     */
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return $ownerRecord instanceof User
            && CredencialDeIntegracion::porQueNo($ownerRecord) === null;
    }

    public function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('Todavía no tiene credencial')
            ->emptyStateDescription('Sin credencial, esta cuenta no puede llamar a la API.')
            ->columns([
                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable(),

                TextColumn::make('abilities')
                    ->label('Qué puede hacer')
                    ->badge()
                    // En castellano y en orden, con un `*` dicho como lo que es. Ver
                    // `CredencialDeIntegracion::comoTexto()`.
                    ->formatStateUsing(fn (PersonalAccessToken $record): array => CredencialDeIntegracion::comoTexto($record))
                    ->state(fn (PersonalAccessToken $record): array => CredencialDeIntegracion::comoTexto($record))
                    ->color(fn (PersonalAccessToken $record): string => in_array('*', $record->abilities ?? [], true)
                        ? 'danger'
                        : 'gray'),

                TextColumn::make('last_used_at')
                    ->label('Último uso')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('Nunca')
                    ->sortable(),

                TextColumn::make('expires_at')
                    ->label('Vence')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('—')
                    ->sortable()
                    // Vencida o por vencer, con el mismo criterio con el que la mira Sanctum.
                    ->color(fn (PersonalAccessToken $record): string => match (true) {
                        $record->expires_at === null => 'gray',
                        $record->expires_at->isPast() => 'danger',
                        $record->expires_at->diffInDays() <= 30 => 'warning',
                        default => 'gray',
                    })
                    ->description(fn (PersonalAccessToken $record): ?string => $record->expires_at?->isPast()
                        ? 'Ya no sirve: hay que emitir otra.'
                        : null),

                TextColumn::make('created_at')
                    ->label('Emitida')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([])
            ->recordActions([
                // ⚠️ Revocar es borrar la fila, y es inmediato: el tercero deja de entrar en
                // la siguiente petición. No hay baja lógica porque un token revocado a medias
                // no es nada: o vale o no vale.
                DeleteAction::make()
                    ->label('Revocar')
                    ->modalHeading('Revocar la credencial')
                    ->modalDescription('El tercero deja de poder llamar a la API en la próxima petición. No se puede deshacer: si hace falta, se emite otra.')
                    ->successNotificationTitle('Credencial revocada'),
            ])
            ->toolbarActions([]);
    }
}
