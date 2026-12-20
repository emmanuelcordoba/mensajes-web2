<?php

namespace App\Filament\Resources\Clientes\Actions;

use App\Models\Cliente;
use App\Services\BorradoDefinitivoDeCliente;
use Filament\Actions\ForceDeleteAction;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
use RuntimeException;
use Throwable;

/**
 * Borrarle los datos a un cliente dado de baja, desde /admin.
 *
 * ⚠️ **REEMPLAZA A UN `ForceDeleteAction::make()` PELADO que estaba acá sin guarda.** No
 * estaba bloqueado: `ClientePolicy` no tenía método `forceDelete()`, y Filament, cuando la
 * policy existe pero le falta el método, **habilita la acción**. El botón aparecía
 * habilitado, sin advertencia y sin dejar registro; sobre un cliente con pedidos devolvía
 * un 500, y sobre uno sin pedidos borraba. Ver `BorradoDefinitivoDeCliente`.
 *
 * ⚠️ **Es un botón con dos finales, y la confirmación dice cuál de los dos va a ser.** Si
 * el cliente no tiene pedidos, su fila se va; si los tiene, la fila se queda vacía, con
 * «Cliente borrado» en el nombre, porque los pedidos no se tocan. Las dos cosas son
 * «borrar sus datos» y ninguna se deshace, pero no son lo mismo, y quien aprieta tiene
 * que saber cuál está apretando.
 *
 * ⚠️ **La confirmación no dice «¿seguro?»: enumera.** Lo mismo que hace
 * `Users\Actions\BorrarDefinitivamente`, y por la misma razón: el alcance exacto se lee
 * antes, no se averigua después.
 *
 * ⚠️ **Y dice también lo que NO se toca**, que es la pregunta que se hace cualquiera
 * antes de apretar: «¿me llevo los pedidos puestos?». Dejar la respuesta a la vista es la
 * mitad de la advertencia.
 *
 * ⚠️ **El botón se muestra deshabilitado, con el motivo, cuando la regla dice que no**
 * —eso es `authorizationTooltip()`—, en vez de desaparecer. «No se puede» a secas haría
 * que alguien lo intente de nuevo mañana; «está asignado a 1 cuenta de panel» es un dato
 * que se puede ir a arreglar.
 */
class BorrarClienteDefinitivamente
{
    public static function make(): ForceDeleteAction
    {
        return ForceDeleteAction::make()
            ->label('Borrar sus datos')
            // Pregunta `ClientePolicy::forceDelete()`, que es la que devuelve el motivo. El
            // registro viaja solo: Filament lo antepone a los argumentos.
            ->authorize('forceDelete')
            ->authorizationTooltip()
            /*
            | ⚠️ **TIENE QUE SER UN CIERRE, Y NO UN TEXTO FIJO.** Un texto fijo acá **pisa
            | el motivo de la política**: `getAuthorizationResponseWithMessage()` de
            | `Filament\Actions\Concerns\CanBeAuthorized` reemplaza el mensaje de la
            | `Response` por éste siempre que esté puesto, no sólo cuando falta. Con
            | «Sólo un administrador…» fijo, un administrador que no podía borrar por
            | los pedidos leía que el problema era su rol. Mentir sobre el motivo es peor
            | que no darlo.
            |
            | Preguntando la misma regla se recupera el motivo real, y el texto del rol
            | queda de respaldo para el único caso en que `porQueNo()` no tiene nada que
            | decir: que el freno sea quien pide. Ese respaldo además no es decorativo —con
            | `authorizationTooltip()` puesto, Filament tira `LogicException` si la
            | negativa queda sin mensaje—.
            */
            ->authorizationMessage(fn (Cliente $record): string => BorradoDefinitivoDeCliente::porQueNo($record)
                ?? 'Sólo un administrador borra los datos de un cliente.')
            ->modalHeading(fn (Cliente $record): string => BorradoDefinitivoDeCliente::seSacaLaFila($record)
                ? 'Borrar el cliente y sus datos'
                : 'Borrar los datos del cliente')
            ->modalDescription(fn (Cliente $record): HtmlString => self::advertencia($record))
            ->modalSubmitActionLabel('Borrar para siempre')
            ->action(function (ForceDeleteAction $action, Cliente $record): void {
                try {
                    $hecho = (new BorradoDefinitivoDeCliente)->ejecutar($record, auth()->user());
                } catch (RuntimeException $e) {
                    // La política ya preguntó lo mismo; esto es la red por si algo cambió
                    // entre que se dibujó la pantalla y se apretó el botón.
                    self::noSeBorro($e->getMessage());
                    $action->halt();

                    return;
                } catch (Throwable $e) {
                    /*
                    | ⚠️ **Y ésta es la red que antes no existía.** Lo que se veía era un
                    | 500 con la pantalla en blanco, porque la acción pelada dejaba subir la
                    | excepción de la clave foránea. Si queda algún camino que la regla no
                    | previó, que al menos se vea adentro del panel y quede en el log.
                    */
                    report($e);

                    self::noSeBorro('No se pudo borrar, y no por una regla del sistema.'
                        .' Quedó registrado el error para poder mirarlo.');
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title('Datos borrados')
                    ->body(self::queSeHizo($hecho))
                    ->send();
            });
    }

    /**
     * Lo que va a pasar, enumerado.
     *
     * ⚠️ Se arma con `queArrastra()` y no con texto fijo: una advertencia que dice «se
     * borrarán sus datos asociados» no es una advertencia. Lo que hace falta es el número.
     */
    protected static function advertencia(Cliente $cliente): HtmlString
    {
        $arrastra = BorradoDefinitivoDeCliente::queArrastra($cliente);
        $nombre = '<strong>'.e($arrastra['cliente']).'</strong>';

        $partes = ['<p><strong>No se deshace.</strong> '.($arrastra['se_saca_la_fila']
            ? 'Se saca la fila del cliente '.$nombre.'.'
            : 'El cliente '.$nombre.' queda en su lugar pero vacío, con «'
                .e(BorradoDefinitivoDeCliente::NOMBRE).'» en el nombre: no se puede sacar'
                .' la fila porque sus pedidos la apuntan.').'</p>'];

        $partes[] = self::lista(self::renglones(array_filter([
            'pedidos a los que se les borra el nombre y el teléfono' => $arrastra['pedidos'],
            'direcciones guardadas, que se borran' => $arrastra['direcciones'],
        ])));

        if ($arrastra['cuenta'] !== null) {
            // Que la cuenta siga en servicio es un caso real y hay que decirlo: la persona
            // todavía puede entrar a la app, y después de esto no.
            $partes[] = $arrastra['cuenta_en_servicio']
                ? '<p><strong>Su cuenta de la app todavía está activa</strong>, así que primero se le da de baja.</p>'
                : '';
            $partes[] = '<p>Y con él su cuenta de la app, <strong>'.e($arrastra['cuenta']).'</strong>, que '
                .($arrastra['se_saca_la_cuenta']
                    ? 'sin cliente no sirve para nada y se borra entera:'
                    : 'tampoco se puede sacar, así que queda vacía y sin contraseña, y le libera su correo:').'</p>';
            $partes[] = self::lista(array_merge(
                [$arrastra['se_saca_la_cuenta'] ? 'la cuenta, con su contraseña' : 'la contraseña, el correo y los dos factores'],
                self::renglones($arrastra['se_borran_de_la_cuenta']),
            ));
        }

        // La otra mitad de la advertencia: qué NO se toca.
        $partes[] = '<p><strong>Los pedidos no se borran nunca</strong> —son datos'
            .' históricos, y la liquidación de los cadetes los lee—. De cada uno se vacían'
            .' sólo el nombre y el teléfono; la dirección, el destino, el detalle, el valor'
            .' y el cadete quedan como están.</p>';

        return new HtmlString(implode('', $partes));
    }

    /** El aviso de que no se borró, que es el mismo en los dos caminos que fallan. */
    protected static function noSeBorro(string $porque): void
    {
        Notification::make()
            ->danger()
            ->title('No se borró')
            ->body($porque)
            ->persistent()
            ->send();
    }

    /**
     * «3 sesiones abiertas».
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
     * @param  array{se_saco_la_fila: bool, pedidos: int, direcciones: int, cuenta: string|null, se_saco_la_cuenta: bool|null}  $hecho
     */
    protected static function queSeHizo(array $hecho): string
    {
        $texto = $hecho['se_saco_la_fila']
            ? 'Se borró el cliente.'
            : 'Se borraron los datos del cliente, que queda como «'
                .BorradoDefinitivoDeCliente::NOMBRE.'» porque sus '
                .number_format($hecho['pedidos'], 0, ',', '.').' pedidos lo apuntan.';

        if ($hecho['cuenta'] === null) {
            return $texto.' No tenía cuenta de la app.';
        }

        return $texto.' Su cuenta de la app, '.$hecho['cuenta'].', '
            .($hecho['se_saco_la_cuenta'] ? 'se borró.' : 'quedó vacía y sin contraseña.');
    }
}
