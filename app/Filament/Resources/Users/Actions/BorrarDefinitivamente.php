<?php

namespace App\Filament\Resources\Users\Actions;

use App\Models\User;
use App\Services\BorradoDefinitivoDeCuenta;
use Filament\Actions\ForceDeleteAction;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use RuntimeException;

/**
 * Sacar de verdad una cuenta dada de baja, desde el listado de /admin.
 *
 * ⚠️ **ES LO ÚNICO DE ESTE LISTADO QUE SACA UNA FILA, y no se deshace.** Por eso la
 * confirmación no dice «¿seguro?»: enumera, una por una, las filas que van a desaparecer y
 * las que van a quedar sin cuenta, con sus cifras. Quien aprieta tiene que poder leer el
 * alcance exacto antes, no averiguarlo después.
 *
 * ⚠️ **Y por eso dice también lo que NO se toca.** El borrado sólo se ofrece sobre cuentas
 * que no figuran en ningún pedido, mensaje, historial de estados, movimiento de cobranza,
 * comercio ni legajo —ver `BorradoDefinitivoDeCuenta`—, y esa es justamente la pregunta que
 * se hace alguien antes de borrar la cuenta de un empleado que se fue. Dejar la respuesta a
 * la vista es la mitad de la advertencia.
 *
 * ⚠️ **No pide escribir nada, a diferencia del borrado definitivo de un cadete**, que exige
 * tipear el número de móvil. No es una inconsistencia: allá el borrado deja 130.000 pedidos
 * sin cadete y borra el legajo con sus documentos, acá por definición no se lleva ni una
 * fila de historia. La fricción se paga donde hay algo que perder.
 *
 * ⚠️ **El botón se muestra deshabilitado, con el motivo, cuando la regla dice que no** —eso
 * es `authorizationTooltip()`—, en vez de desaparecer. Es la diferencia con el resto de los
 * botones del panel, y es a propósito: «no se puede» a secas haría que alguien lo intente de
 * nuevo mañana. El motivo es un dato —«figura en 4.302 pedidos»— que se puede ir a
 * comprobar, y en el caso más común dice además dónde sí se borra.
 */
class BorrarDefinitivamente
{
    public static function make(): ForceDeleteAction
    {
        return ForceDeleteAction::make()
            ->label('Borrar definitivamente')
            // Pregunta `UserPolicy::forceDelete()`, que es la que devuelve el motivo. El
            // registro viaja solo: Filament lo antepone a los argumentos.
            ->authorize('forceDelete')
            ->authorizationTooltip()
            /*
            | ⚠️ **TIENE QUE SER UN CIERRE, Y NO UN TEXTO FIJO.** Un texto fijo acá **pisa
            | el motivo de la política**: `getAuthorizationResponseWithMessage()` de
            | `Filament\Actions\Concerns\CanBeAuthorized` reemplaza el mensaje de la
            | `Response` por éste siempre que esté puesto, no sólo cuando falta. Con
            | «Sólo un administrador…» fijo, un administrador que no podía borrar por los
            | pedidos leía que el problema era su rol.
            |
            | El texto del rol queda de respaldo, que es el caso que `UserPolicy::forceDelete()`
            | niega sin mensaje a propósito: cuando el freno es quien pide y no la cuenta.
            | Y no es decorativo —con `authorizationTooltip()` puesto, Filament tira
            | `LogicException` si la negativa queda sin mensaje—.
            */
            ->authorizationMessage(fn (User $record): string => BorradoDefinitivoDeCuenta::porQueNo($record)
                ?? 'Sólo un administrador puede borrar una cuenta definitivamente.')
            ->modalHeading('Borrar definitivamente la cuenta')
            ->modalDescription(fn (User $record): HtmlString => self::advertencia($record))
            ->modalSubmitActionLabel('Borrar para siempre')
            ->action(function (ForceDeleteAction $action, User $record): void {
                try {
                    $hecho = (new BorradoDefinitivoDeCuenta)->ejecutar($record, auth()->user());
                } catch (RuntimeException $e) {
                    // La política ya preguntó lo mismo; esto es la red por si algo cambió
                    // entre que se dibujó el listado y se apretó el botón.
                    Notification::make()
                        ->danger()
                        ->title('No se borró')
                        ->body($e->getMessage())
                        ->persistent()
                        ->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Cuenta borrada')
                    ->body(self::queSeHizo($record, $hecho))
                    ->send();
            });
    }

    /**
     * Lo que va a pasar, enumerado.
     *
     * ⚠️ Se arma con `queArrastra()` y no con texto fijo: una advertencia que dice «se
     * borrarán sus datos asociados» no es una advertencia. Lo que hace falta es el número.
     */
    protected static function advertencia(User $cuenta): HtmlString
    {
        $arrastra = BorradoDefinitivoDeCuenta::queArrastra($cuenta);

        $partes = ['<p><strong>No se deshace.</strong> Se saca la fila de la cuenta <strong>'
            .e($arrastra['cuenta']).'</strong>, y con ella:</p>'];

        $partes[] = self::lista(array_merge(
            // Siempre está, y se nombra: es lo que de verdad se pierde cuando la cuenta
            // no arrastra nada más.
            ['la cuenta, con su contraseña y su segundo factor'],
            self::renglones($arrastra['se_borran']),
        ));

        if ($arrastra['se_anulan'] !== []) {
            $partes[] = '<p>Y queda sin cuenta, conservando el registro:</p>';
            $partes[] = self::lista(self::renglones($arrastra['se_anulan']));
        }

        // La otra mitad de la advertencia: qué NO se toca. Siempre está, porque el botón
        // sólo se habilita cuando la lista de frenos está vacía.
        $partes[] = '<p>No se toca nada más. Esta cuenta no figura en ningún pedido,'
            .' mensaje, registro del historial de estados, movimiento de cobranza, comercio'
            .' de la app ni legajo de cadete: si figurara en alguno, este botón estaría'
            .' deshabilitado.</p>';

        return new HtmlString(implode('', $partes));
    }

    /**
     * «3 passkeys», «1 sesión abierta».
     *
     * @param  array<string, int>  $cosas
     * @return list<string>
     */
    protected static function renglones(array $cosas): array
    {
        $renglones = [];

        foreach ($cosas as $que => $cuantos) {
            $renglones[] = number_format($cuantos, 0, ',', '.').' '.$que;
        }

        return $renglones;
    }

    /** @param  list<string>  $renglones */
    protected static function lista(array $renglones): string
    {
        if ($renglones === []) {
            return '';
        }

        return '<ul class="list-disc ps-5">'
            .implode('', array_map(fn (string $renglon): string => '<li>'.e($renglon).'</li>', $renglones))
            .'</ul>';
    }

    /**
     * Qué se hizo, para el aviso de después.
     *
     * @param  array{sesiones: int, credenciales: int, reportes_sin_cuenta: int}  $hecho
     */
    protected static function queSeHizo(User $cuenta, array $hecho): string
    {
        $texto = 'Se borró la cuenta de '.$cuenta->email.'.';

        if ($hecho['credenciales'] > 0) {
            $texto .= ' Se revocaron '.$hecho['credenciales'].' credenciales de integración.';
        }

        if ($hecho['reportes_sin_cuenta'] > 0) {
            $texto .= ' Quedaron sin cuenta '.$hecho['reportes_sin_cuenta'].' reportes de error.';
        }

        return $texto;
    }
}
