<?php

namespace App\Policies;

use App\Models\Rol;
use App\Models\User;
use App\Services\BorradoDefinitivoDeCuenta;
use Illuminate\Auth\Access\Response;

/**
 * Quién toca qué cuenta desde el panel.
 *
 * ⚠️ `update()`, `delete()`, `restore()` y `forceDelete()` miran al usuario de destino, no
 * sólo al rol de quien pide. La cuenta de un administrador sólo la toca otro
 * administrador: si un empleado pudiera cambiarle la contraseña o el email, todo lo que el
 * panel reserva a admin quedaría a un paso de él. Eso es SEC-9, y la regla vive en
 * `User::puedeAdministrarA()` para que la lean el controlador y el listado sin copiarla.
 *
 * ⚠️ `delete()` es sólo de administradores, como en el sistema viejo —la ruta
 * `ajax.users.eliminar` lleva `rol:admin`—. Pero allá el listado dibujaba el botón de
 * borrar **para todos**, sin preguntar nada: un empleado lo apretaba y recibía 403. Acá
 * el listado pregunta esta política antes de dibujarlo, que es la diferencia entre un
 * botón que no está y uno que falla.
 */
class UserPolicy
{
    /** Entran los dos roles de oficina, como el grupo de rutas del sistema viejo. */
    public function viewAny(User $user): bool
    {
        return $user->tieneRol([Rol::ADMIN, Rol::EMPLEADO]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    /**
     * Sólo un administrador crea otro administrador. Ver SEC-4.
     *
     * Vive acá y no sólo en el validador porque la pregunta la hace también el
     * formulario, que necesita saber si ofrecer ese rol en el desplegable.
     */
    public function asignarRolDeAdmin(User $user): bool
    {
        return $user->tieneRol(Rol::ADMIN);
    }

    public function update(User $user, User $otro): bool
    {
        return $this->viewAny($user) && $user->puedeAdministrarA($otro);
    }

    public function delete(User $user, User $otro): bool
    {
        // Nadie se borra a sí mismo: el siguiente clic sería contra una cuenta que ya no
        // entra. El sistema viejo no lo impedía.
        if ($user->id === $otro->id) {
            return false;
        }

        return $user->tieneRol(Rol::ADMIN) && $user->puedeAdministrarA($otro);
    }

    /**
     * Volver a poner en servicio una cuenta dada de baja.
     *
     * Lo mismo que darla de baja, y por el mismo motivo: es la operación inversa, y quien
     * no puede sacar una cuenta de circulación tampoco puede devolverla. Un empleado ve
     * las bajas —le sirve para saber por qué alguien no entra— pero no las toca.
     *
     * ⚠️ No lleva la comprobación de «uno mismo» que sí lleva `delete()`: una cuenta dada
     * de baja no entra al panel, así que quien pide esto nunca es la cuenta de destino.
     */
    public function restore(User $user, User $otro): bool
    {
        return $user->tieneRol(Rol::ADMIN) && $user->puedeAdministrarA($otro);
    }

    /**
     * Sacar la fila, de verdad, cuando la cuenta ya está dada de baja.
     *
     * ⚠️ Devuelve `Response` y no `bool` porque la negativa tiene que poder explicarse: el
     * listado muestra el motivo en lugar del botón, y el motivo es un dato —«figura en
     * 4.302 pedidos»— que quien mira puede ir a comprobar. Es la misma forma que
     * `CadetePolicy::forceDelete()`.
     *
     * La regla sobre la cuenta vive en `BorradoDefinitivoDeCuenta::porQueNo()`, que es la
     * que aplica el servicio antes de escribir; acá se pregunta la misma. Lo que se decide
     * acá es sólo lo que depende de quién pide.
     *
     * ⚠️ `puedeAdministrarA()` no hace falta: lo primero que exige esto es ser
     * administrador, y un administrador puede administrar a cualquiera. Se nombra igual en
     * el docblock de la clase porque la regla es la misma; lo que cambia es que acá ya
     * está cubierta.
     */
    public function forceDelete(User $user, User $otro): Response
    {
        // Sin mensaje, y es a propósito: «sólo un administrador» repetido en las diez
        // filas no le dice nada a un empleado que ya sabe que no puede. Los motivos que sí
        // se muestran son los que esa persona puede ir a comprobar.
        if (! $user->tieneRol(Rol::ADMIN) || $user->id === $otro->id) {
            return Response::deny();
        }

        $motivo = BorradoDefinitivoDeCuenta::porQueNo($otro);

        return $motivo === null
            ? Response::allow()
            : Response::deny($motivo);
    }
}
