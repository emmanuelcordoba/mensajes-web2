<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Borrarle los datos a una cuenta que no se puede sacar de la base.
 *
 * Es la otra mitad de `BorradoDefinitivoDeCuenta`. Aquél saca la fila, y sólo puede
 * hacerlo cuando la cuenta no figura en ninguna otra tabla. Esto es para cuando sí
 * figura: **3.322 de los 7.316 clientes con cuenta tienen pedidos cargados por ella**
 * —medido sobre la copia de producción el 2026-12-19—, y `pedidos.user_id` apunta a
 * `users` con NO ACTION, así que la fila no sale.
 *
 * ⚠️ **No es una baja.** La baja es reversible y pasa todo el tiempo; esto no se deshace.
 * Lo que queda después es una fila que sirve para que los pedidos sigan teniendo a quién
 * apuntar, y nada más: no tiene nombre, no tiene mail, no tiene contraseña y no hay
 * forma de entrar con ella.
 *
 * ⚠️ **El mail se reemplaza, y eso es parte del borrado, no un efecto secundario.**
 * `users.email` es UNIQUE: si se dejara puesto, la dirección real de la persona seguiría
 * ocupada en el sistema y no podría volver a registrarse con ella. El reemplazo usa el
 * dominio `.invalid`, que está reservado por la RFC 2606 justamente para esto y no puede
 * existir, y respeta el CHECK de minúsculas sin espacios de `users_email_normalizado_check`.
 *
 * ⚠️ **`password` queda en NULL y no en un hash al azar.** Un hash al azar es una
 * contraseña que alguien podría llegar a acertar; NULL no es ninguna contraseña, y
 * `Auth` no valida contra NULL. Lo mismo con los dos factores y el código de
 * verificación: no se revocan, se van.
 *
 * Qué pasa con cada cosa:
 *
 * | Dónde                          | Qué se hace | Por qué                                      |
 * |--------------------------------|-------------|----------------------------------------------|
 * | `users` (la fila)              | se vacía    | no se puede sacar: la frenan los pedidos      |
 * | `sessions`, `passkeys`         | se borran   | son la forma de entrar, y no debe quedar una  |
 * | `user_fotos`                   | se borran   | una foto es un dato personal                  |
 * | credenciales de integración    | se borran   | ídem, y además dan acceso                     |
 * | `error_logs.user_id`           | se anula    | el reporte sigue valiendo sin quién lo vio    |
 * | `pedidos`, historial, mensajes | **nada**    | son historia, y los lee la liquidación        |
 *
 * ⚠️ `passkeys` y `user_fotos` son CASCADE sobre `users`, así que al sacar la fila se
 * iban solas. Acá la fila se queda, de modo que **hay que borrarlas a mano**: es
 * exactamente el renglón que se olvida al pasar de borrar a anonimizar.
 */
class AnonimizacionDeCuenta
{
    /** El dominio reservado por la RFC 2606 para direcciones que no pueden existir. */
    public const DOMINIO = 'borradas.invalid';

    /**
     * Por qué no se le pueden borrar los datos, o null si se puede.
     *
     * Una sola condición, y es la misma que la del borrado: que ya esté dada de baja. No
     * se le vacían los datos a una cuenta en uso; primero la baja, que es reversible.
     *
     * ⚠️ A diferencia de `BorradoDefinitivoDeCuenta::porQueNo()`, **figurar en otras
     * tablas no frena nada**, porque justamente es el caso para el que esto existe.
     */
    public static function porQueNo(User $cuenta): ?string
    {
        if (! $cuenta->trashed()) {
            return 'La cuenta de '.$cuenta->email.' no está dada de baja.'
                .' Borrarle los datos es sólo para las que ya lo están.';
        }

        if ($cuenta->anonimizada_at !== null) {
            return 'A la cuenta ya le borraron los datos.';
        }

        return null;
    }

    /**
     * El borrado de los datos. Devuelve cuántas filas tocó cada cosa.
     *
     * @return array{sesiones: int, passkeys: int, fotos: int, credenciales: int, reportes_sin_cuenta: int}
     *
     * @throws RuntimeException Si la regla lo niega.
     */
    public function ejecutar(User $cuenta, ?User $autor = null): array
    {
        $motivo = self::porQueNo($cuenta);

        if ($motivo !== null) {
            // Llegar acá significa que la pantalla ofreció algo que la regla niega.
            throw new RuntimeException($motivo);
        }

        $email = $cuenta->email;
        $id = $cuenta->id;

        $resultado = DB::transaction(function () use ($cuenta): array {
            $sesiones = DB::table('sessions')->where('user_id', $cuenta->id)->delete();
            $passkeys = DB::table('passkeys')->where('user_id', $cuenta->id)->delete();
            $fotos = $cuenta->foto()->delete();
            $credenciales = $cuenta->tokens()->delete();

            /*
            | El reporte sigue valiendo sin la cuenta: lo que se pierde es quién lo vio.
            | Misma decisión que `BorradoDefinitivoDeCuenta`, y por eso mismo `error_logs`
            | no tiene clave foránea: un reporte puede venir de una cuenta que ya no está.
            */
            $reportes = ErrorLog::query()->where('user_id', $cuenta->id)->update(['user_id' => null]);

            $cuenta->forceFill(self::comoQueda($cuenta))->saveQuietly();

            return [
                'sesiones' => $sesiones,
                'passkeys' => $passkeys,
                'fotos' => $fotos,
                'credenciales' => $credenciales,
                'reportes_sin_cuenta' => $reportes,
            ];
        });

        // ⚠️ `warning` y no `info`: no se deshace. Y el mail viejo va en el renglón porque
        // después de esto no está en ningún otro lado, y es lo único que permite contestar
        // «¿qué pasó con la cuenta de fulano?».
        Log::warning('Borrado de datos de cuenta', [
            'user_id' => $id,
            'email' => $email,
            'autor' => $autor?->email,
            'resultado' => $resultado,
        ]);

        return $resultado;
    }

    /**
     * Cómo queda la fila: todo lo que identifica a la persona, afuera.
     *
     * ⚠️ `name` es NOT NULL, así que va texto y no NULL. El resto son nullables y quedan
     * en NULL, que es lo que corresponde: no hay un valor «vacío» de una contraseña.
     *
     * ⚠️ `rol_id` se conserva. No es un dato de la persona sino de la fila, y los
     * listados de /admin filtran por rol: una cuenta sin rol se escondería de la pantalla
     * que tiene que poder mostrarla.
     *
     * @return array<string, mixed>
     */
    protected static function comoQueda(User $cuenta): array
    {
        return [
            'name' => 'Cuenta borrada',
            'email' => 'borrada-'.$cuenta->id.'@'.self::DOMINIO,
            'password' => null,
            'remember_token' => null,
            'email_verified_at' => null,
            'iniciales' => null,
            'codigo_de_verificacion' => null,
            'codigo_generado_at' => null,
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
            'ips_api_permitidas' => null,
            'cliente_asignado_id' => null,
            'anonimizada_at' => Carbon::now(),
        ];
    }
}
