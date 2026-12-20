<?php

namespace App\Services;

use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\ErrorLog;
use App\Models\LogEstadoPedido;
use App\Models\Mensaje;
use App\Models\MovimientoCobranzaSaldo;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Sacar de verdad una cuenta que ya está dada de baja y no arrastra historia.
 *
 * Es el borrado definitivo del listado de /admin. La baja lógica ya pasó —la cuenta no
 * entra y no aparece—, y lo que falta es la otra mitad: sacar la fila.
 *
 * ⚠️ **SÓLO BORRA LAS CUENTAS QUE NO ARRASTRAN NADA, y eso es la mitad del diseño.**
 * Medido sobre la copia de producción el 2026-12-18: de las 1.440 cuentas dadas de baja,
 * **11** no figuran en ninguna otra tabla. Las otras 1.429 aparecen en 652.903 pedidos,
 * 2.400.662 registros del historial de estados, 6.229 mensajes o tienen un legajo de
 * cadete. Esas se quedan dadas de baja: el pedido que entregó un cadete y el renglón del
 * historial que dice quién cambió el estado son **datos históricos que las estadísticas
 * leen**, y siguen valiendo aunque la persona ya no trabaje acá. Decisión del 2026-12-18.
 *
 * ⚠️ **Por eso esto no anula ni mueve nada de la historia, a diferencia de
 * `BorradoDefinitivoDeCadete`**: allá hay un legajo que sale del padrón y los pedidos
 * quedan sin cadete a propósito; acá, si hay una sola fila apuntando a la cuenta, el
 * borrado se niega y dice cuántas son. Son dos operaciones distintas y conviene no
 * confundirlas: el legajo de un cadete se borra desde Cadetes → Dados de baja, **y esa
 * pantalla ya se lleva su cuenta**. Esto cubre las cuentas que aquélla no alcanza: las de
 * oficina, las de comercio, las de integración, y las de cadete que quedaron sin legajo.
 *
 * Qué pasa con cada cosa:
 *
 * | Dónde                               | Qué se hace    | Por qué                                              |
 * |-------------------------------------|----------------|------------------------------------------------------|
 * | `users`                             | se borra       | es lo que se pidió                                   |
 * | `user_fotos`, `passkeys`            | se borran      | CASCADE en el esquema, y no sirven sin la cuenta     |
 * | `sessions`                          | se borran      | una sesión de una cuenta que ya no existe            |
 * | `personal_access_tokens`            | se borran      | la credencial de integración no sobrevive a la cuenta |
 * | `error_logs.user_id`                | se anula       | sin clave foránea; el reporte sigue siendo del error  |
 * | pedidos, historial, mensajes, cobranzas, comercios, legajos | **nada** | con una sola fila, el borrado se niega |
 *
 * ⚠️ **Las sesiones y las credenciales se borran a mano porque la base no las borra
 * sola.** `sessions.user_id` no tiene clave foránea —es la tabla de sesiones de Laravel— y
 * `personal_access_tokens` es polimórfica, así que tampoco. Sin esto quedarían filas
 * apuntando a un id que ya no existe, que es justo lo que el esquema nuevo vino a evitar;
 * y en el caso de la credencial de integración sería además una fila con el hash de un
 * token que no debería seguir existiendo. Ver `CredencialDeIntegracion`.
 *
 * ⚠️ **Todo en una transacción**: o pasa todo o no pasa nada. El `forceDelete()` de la
 * cuenta va último, para que los CASCADE se disparen con el resto ya resuelto.
 */
class BorradoDefinitivoDeCuenta
{
    /**
     * Por qué no se puede borrar definitivamente, o null si se puede.
     *
     * Son dos cosas, y las dos miran a la cuenta y no a quién pide:
     *
     * - **Que no esté dada de baja.** El borrado definitivo es sólo para la que ya salió.
     *   Sobre una cuenta en uso no se ofrece ni se acepta: primero se la da de baja, que
     *   es reversible, y recién después esto.
     * - **Que no figure en ninguna otra tabla.** Ver el docblock de la clase.
     *
     * ⚠️ `$elComercioQueSeVaConElla` es para cuando esta cuenta se borra **junto con su
     * cliente**: ver `loQueFrena()`.
     *
     * ⚠️ Las preguntas sobre **quién** pide —el rol, y que nadie se borre a sí mismo—
     * viven en `UserPolicy::forceDelete()`, igual que en la baja. Acá sólo está lo que
     * depende de la cuenta de destino, que es lo que el listado necesita para decidir si
     * dibuja el botón o muestra el motivo.
     */
    public static function porQueNo(User $cuenta, ?Cliente $elComercioQueSeVaConElla = null): ?string
    {
        if (! $cuenta->trashed()) {
            return 'La cuenta de '.$cuenta->email.' no está dada de baja. El borrado definitivo es sólo para las que ya lo están.';
        }

        $frenos = self::loQueFrena($cuenta, $elComercioQueSeVaConElla);

        if ($frenos === []) {
            return null;
        }

        $enumerado = self::enumerar(array_map(
            fn (int $cuantos, string $que): string => self::cifra($cuantos).' '.$que,
            $frenos,
            array_keys($frenos),
        ));

        $motivo = 'La cuenta de '.$cuenta->email.' figura en '.$enumerado
            .', que quedarían sin cuenta. Sólo se borran definitivamente las cuentas que no arrastran historia.';

        // El caso más frecuente con diferencia —1.403 de las 1.440— y tiene su propia
        // pantalla, así que conviene decir cuál es en vez de dejar un no a secas.
        if (array_key_exists(self::LEGAJOS, $frenos)) {
            $motivo .= ' El legajo de un cadete se borra desde Cadetes → Dados de baja, y esa pantalla se lleva la cuenta con él.';
        }

        return $motivo;
    }

    /**
     * Qué se lleva el borrado, para poder decirlo antes de apretarlo.
     *
     * `se_borran` y `se_anulan` son lo que va a pasar; `frena` es lo que lo impide, y en
     * una cuenta borrable está vacío. El listado muestra las tres cosas: la advertencia
     * necesita enumerar lo que desaparece, y que la lista de frenos esté vacía es
     * justamente lo que hay que poder leer antes de confirmar.
     *
     * @return array{cuenta: string, se_borran: array<string, int>, se_anulan: array<string, int>, frena: array<string, int>}
     */
    public static function queArrastra(User $cuenta): array
    {
        return [
            'cuenta' => $cuenta->email,
            'se_borran' => array_filter([
                'fotos' => $cuenta->foto()->count(),
                'passkeys' => DB::table('passkeys')->where('user_id', $cuenta->id)->count(),
                'sesiones abiertas' => DB::table('sessions')->where('user_id', $cuenta->id)->count(),
                'credenciales de integración' => $cuenta->tokens()->count(),
            ]),
            'se_anulan' => array_filter([
                'reportes de error' => self::reportesDeError($cuenta)->count(),
            ]),
            'frena' => self::loQueFrena($cuenta),
        ];
    }

    /**
     * El borrado. Devuelve cuántas filas tocó cada cosa.
     *
     * @return array{sesiones: int, credenciales: int, reportes_sin_cuenta: int}
     *
     * @throws RuntimeException Si la regla lo niega.
     */
    public function ejecutar(User $cuenta, ?User $autor = null): array
    {
        $motivo = self::porQueNo($cuenta);

        if ($motivo !== null) {
            // Llegar acá significa que el listado ofreció algo que la regla niega.
            throw new RuntimeException($motivo);
        }

        $email = $cuenta->email;
        $id = $cuenta->id;

        $resultado = DB::transaction(function () use ($cuenta): array {
            // Sin clave foránea las dos, así que la base no las borra sola.
            $sesiones = DB::table('sessions')->where('user_id', $cuenta->id)->delete();
            $credenciales = $cuenta->tokens()->delete();

            // El reporte sigue valiendo sin la cuenta: lo que se pierde es quién lo vio.
            $reportes = self::reportesDeError($cuenta)->update(['user_id' => null]);

            // Último, para que los CASCADE de `user_fotos` y `passkeys` se disparen con
            // todo lo demás ya resuelto. `forceDelete()` y no `delete()`: la cuenta usa
            // SoftDeletes y ya está dada de baja, así que un `delete()` no haría nada.
            $cuenta->forceDelete();

            return [
                'sesiones' => $sesiones,
                'credenciales' => $credenciales,
                'reportes_sin_cuenta' => $reportes,
            ];
        });

        // ⚠️ `warning` y no `info`: saca una fila de verdad y no se deshace. Si alguien
        // pregunta después qué pasó con la cuenta tal, esto es lo que queda.
        Log::warning('Borrado definitivo de cuenta', [
            'user_id' => $id,
            'email' => $email,
            'autor' => $autor?->email,
            'resultado' => $resultado,
        ]);

        return $resultado;
    }

    /** Cómo se nombra el legajo de cadete, que además es el freno más frecuente. */
    protected const LEGAJOS = 'legajos de cadete';

    /**
     * En qué tablas figura la cuenta, con cuántas filas en cada una.
     *
     * Son las seis que apuntan a `users` con NO ACTION: con una sola fila en cualquiera
     * de ellas, el `forceDelete()` sería un error de clave foránea. Las otras dos
     * —`user_fotos` y `passkeys`— son CASCADE y no frenan nada.
     *
     * ⚠️ `withTrashed()` en las cuatro que lo usan. Una fila dada de baja **sigue siendo
     * una fila con la clave foránea puesta**, y la base no distingue: sin esto el conteo
     * diría cero y el borrado reventaría igual. Es la misma advertencia que
     * `BorradoDefinitivoDeCadete`.
     *
     * Devuelve sólo las que tienen algo, para poder enumerarlas tal cual.
     *
     * ⚠️ **`$elComercioQueSeVaConElla` descuenta ese cliente del conteo de comercios**, y
     * existe para `BorradoDefinitivoDeCliente`: ahí el cliente se borra y la cuenta se va
     * con él, así que preguntarle a esta función sin descontarlo devolvería siempre
     * «figura en 1 comercio de la app» —el que se está por borrar— y el borrado se
     * frenaría a sí mismo. Pública por lo mismo: la regla es una sola y la leen dos.
     *
     * @return array<string, int>
     */
    public static function loQueFrena(User $cuenta, ?Cliente $elComercioQueSeVaConElla = null): array
    {
        return array_filter([
            'pedidos' => Pedido::withTrashed()->where('user_id', $cuenta->id)->count(),
            'registros del historial de estados' => LogEstadoPedido::query()->where('user_id', $cuenta->id)->count(),
            'mensajes' => Mensaje::withTrashed()->where('user_id', $cuenta->id)->count(),
            'movimientos de cobranza' => MovimientoCobranzaSaldo::query()->where('user_id', $cuenta->id)->count(),
            'comercios de la app' => Cliente::withTrashed()
                ->where('user_id', $cuenta->id)
                ->when(
                    $elComercioQueSeVaConElla !== null,
                    fn (Builder $busqueda) => $busqueda->whereKeyNot($elComercioQueSeVaConElla->getKey()),
                )
                ->count(),
            self::LEGAJOS => Cadete::withTrashed()->where('user_id', $cuenta->id)->count(),
        ]);
    }

    /**
     * Los reportes de error de esta cuenta.
     *
     * ⚠️ `error_logs.user_id` **no tiene clave foránea**, y es a propósito: un reporte
     * puede venir de una cuenta que ya no está. Por eso no frena el borrado y en cambio se
     * anula: la columna es nullable y el reporte sigue siendo del error.
     *
     * @return Builder<ErrorLog>
     */
    protected static function reportesDeError(User $cuenta)
    {
        return ErrorLog::query()->where('user_id', $cuenta->id);
    }

    /** Con separador de miles, como el resto de las cifras del panel. */
    protected static function cifra(int $cuantos): string
    {
        return number_format($cuantos, 0, ',', '.');
    }

    /**
     * «a», «a y b», «a, b y c».
     *
     * @param  list<string>  $cosas
     */
    protected static function enumerar(array $cosas): string
    {
        if (count($cosas) === 1) {
            return $cosas[0];
        }

        $ultima = array_pop($cosas);

        return implode(', ', $cosas).' y '.$ultima;
    }
}
