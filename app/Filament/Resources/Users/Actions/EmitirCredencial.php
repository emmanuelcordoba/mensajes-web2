<?php

namespace App\Filament\Resources\Users\Actions;

use App\Models\User;
use App\Services\CredencialDeIntegracion;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * Emitir —o rotar— la credencial de una cuenta de integración.
 *
 * ⚠️ **El token se muestra UNA SOLA VEZ y no queda guardado** (SEC-5). Por eso el aviso es
 * persistente: una notificación que se va sola dejaría al operador con una credencial que no
 * puede volver a leer y que ya revocó la anterior. Hay que cerrarlo a mano.
 *
 * ⚠️ **Y por eso también se muestra en un bloque aparte y no en una línea de texto corrido**:
 * el token es largo y hay que poder seleccionarlo entero sin arrastrar sobre el resto del
 * mensaje.
 *
 * El botón no se dibuja cuando la regla dice que no —ver `CredencialDeIntegracion::porQueNo()`—
 * y el servicio vuelve a preguntar antes de escribir: el que se desincroniza en silencio es el
 * listado, que ofrece algo que después falla. Es la misma forma que `BajaDeCliente`.
 */
class EmitirCredencial
{
    public static function make(): Action
    {
        return Action::make('emitirCredencial')
            ->label('Credencial de API')
            ->icon('heroicon-o-key')
            ->color('warning')
            // Sólo las cuentas de integración la tienen. Para el resto el botón no existe,
            // así que nadie se pregunta por qué no funciona.
            ->visible(fn (User $record): bool => CredencialDeIntegracion::porQueNo($record) === null)
            ->modalHeading('Emitir una credencial de API')
            ->modalDescription(fn (User $record): HtmlString => self::queVaAPasar($record))
            ->modalSubmitActionLabel('Emitir')
            ->schema([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->default(CredencialDeIntegracion::NOMBRE_POR_OMISION)
                    ->required()
                    ->maxLength(CredencialDeIntegracion::LARGO_DEL_NOMBRE)
                    // ⚠️ El nombre no es decorativo: emitir con uno que ya existe revoca el
                    // anterior de ESE nombre y deja los demás en pie. Es lo que deja tener una
                    // credencial de prueba y una productiva y rotar una sola.
                    ->helperText('Uno por integración y por ambiente. Si ya hay una con este nombre, se revoca.'),

                CheckboxList::make('permisos')
                    ->label('Qué puede hacer')
                    ->options(CredencialDeIntegracion::PERMISOS)
                    ->default(array_keys(CredencialDeIntegracion::PERMISOS))
                    ->required()
                    // ⚠️ Al menos uno, y la razón no es de formulario: `createToken()` sin
                    // permisos deja `['*']`, que pasa cualquier comprobación presente y
                    // futura. Una credencial sin permisos no sería inofensiva, sería total.
                    ->minItems(1)
                    ->helperText('Sin ninguno no se emite: un token sin permisos explícitos tendría todos.'),
            ])
            ->action(function (User $record, array $data): void {
                $motivo = CredencialDeIntegracion::porQueNo($record);

                if ($motivo !== null) {
                    Notification::make()
                        ->danger()
                        ->title('No se puede emitir')
                        ->body($motivo)
                        ->persistent()
                        ->send();

                    return;
                }

                /** @var list<string> $permisos */
                $permisos = $data['permisos'];

                $credencial = (new CredencialDeIntegracion)->emitir(
                    $record,
                    is_string($data['nombre'] ?? null) ? $data['nombre'] : null,
                    $permisos,
                );

                Notification::make()
                    ->success()
                    ->title('Credencial emitida: copiala ahora')
                    ->body(new HtmlString(
                        '<p class="mb-2">No se vuelve a mostrar. Si se pierde, hay que emitir otra.</p>'
                        .'<code class="block select-all break-all rounded bg-gray-100 p-2 text-xs dark:bg-gray-800">'
                        .e($credencial->plainTextToken)
                        .'</code>'
                    ))
                    ->persistent()
                    ->send();
            });
    }

    /**
     * Qué se va a llevar puesto esta emisión, dicho antes de hacerla.
     *
     * ⚠️ Es la parte que evita el accidente: el operador tiene que saber que está por dejar
     * sin funcionar la credencial que el tercero está usando, y con qué nombre.
     */
    public static function queVaAPasar(User $record): HtmlString
    {
        $tiene = CredencialDeIntegracion::suyas($record);

        $texto = 'El token se muestra una sola vez y no queda guardado: copialo cuando aparezca.';

        if ($tiene->isNotEmpty()) {
            $nombres = $tiene->pluck('name')->unique()->implode('», «');
            $texto .= '<br><br><strong>Esta cuenta ya tiene credencial</strong> («'.e($nombres).'»). '
                .'Emitir con un nombre que ya existe revoca esa y deja de funcionar en el momento.';
        }

        return new HtmlString($texto);
    }
}
