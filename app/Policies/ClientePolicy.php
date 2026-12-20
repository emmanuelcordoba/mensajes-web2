<?php

namespace App\Policies;

use App\Models\Cliente;
use App\Models\Rol;
use App\Models\User;
use App\Services\BajaDeCliente;
use App\Services\BorradoDefinitivoDeCliente;
use Illuminate\Auth\Access\Response;

/**
 * Quién toca qué cliente desde el panel.
 *
 * El mismo recorte que el sistema viejo hacía con las rutas: el grupo deja entrar a
 * empleado y admin, y `clientes.destroy` suma `rol:admin` encima, así que un empleado
 * recibe 403 al borrar. Dar de baja un cliente se lleva sus pedidos y su cuenta de la
 * app, y eso no queda al alcance de cualquier rol. Ver SEC-4.
 */
class ClientePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->tieneRol([Rol::ADMIN, Rol::EMPLEADO]);
    }

    public function create(User $user): bool
    {
        return $this->viewAny($user);
    }

    public function update(User $user, Cliente $cliente): bool
    {
        return $this->viewAny($user);
    }

    /**
     * ⚠️ Devuelve una `Response` y no un bool para poder decir POR QUÉ no.
     *
     * Son dos negativas distintas: no tener el rol, y que el cliente esté asignado a una
     * cuenta de panel (PANEL-6). La segunda se arregla, y para arreglarla hay que
     * leerla; un 403 a secas no dice nada.
     *
     * La regla de negocio vive en `BajaDeCliente::porQueNo()`, que es la que aplica el
     * servicio antes de escribir. Acá se pregunta la misma.
     */
    public function delete(User $user, Cliente $cliente): Response
    {
        if (! $user->tieneRol(Rol::ADMIN)) {
            return Response::deny('Sólo un administrador da de baja un cliente.');
        }

        $motivo = BajaDeCliente::porQueNo($cliente);

        return $motivo === null
            ? Response::allow()
            : Response::deny($motivo);
    }

    /**
     * Recuperar un cliente dado de baja.
     *
     * El mismo rol que la baja: si dar de baja es de administrador, deshacerlo también.
     *
     * ⚠️ Recuperar el cliente **no recupera sus pedidos**, que `BajaDeCliente` dio de
     * baja uno por uno. Es una asimetría real de la baja, no de esta política.
     */
    public function restore(User $user, Cliente $cliente): bool
    {
        return $user->tieneRol(Rol::ADMIN);
    }

    /**
     * Borrarle los datos: sacar la fila si se puede, y vaciarla si no.
     *
     * ⚠️ **ESTE MÉTODO ES LO QUE EVITA UN 500, y su ausencia era el bug.** Filament,
     * cuando la policy existe pero le falta el método de la acción, **habilita la acción**
     * —el final de `get_authorization_response()` en `vendor/filament/filament/src/helpers.php`—.
     * Así que `EditCliente` ofrecía un borrado definitivo sin guarda: sobre un cliente con
     * pedidos lo frenaba la clave foránea con un 500, y sobre uno sin pedidos borraba, sin
     * advertencia y sin dejar registro. Un método que falta no es una negativa.
     *
     * ⚠️ **Desde el 2026-12-19 un cliente con pedidos SÍ pasa por acá.** Antes su
     * historia era una negativa; ahora es el desvío al otro camino, el de vaciarle la
     * fila. Una persona tiene derecho a que le borren sus datos aunque haya pedido mil
     * enviós, y los enviós siguen siendo del cadete que los hizo. Lo único que todavía
     * niega es que una cuenta de panel lo tenga asignado, que no es historia sino un
     * permiso vigente. Ver `BorradoDefinitivoDeCliente`.
     *
     * ⚠️ Devuelve una `Response` y no un bool para poder decir POR QUÉ no, igual que
     * `delete()`. La regla vive en `BorradoDefinitivoDeCliente::porQueNo()`, que es la que
     * aplica el servicio antes de escribir. Acá se pregunta la misma.
     */
    public function forceDelete(User $user, Cliente $cliente): Response
    {
        if (! $user->tieneRol(Rol::ADMIN)) {
            return Response::deny('Sólo un administrador borra los datos de un cliente.');
        }

        $motivo = BorradoDefinitivoDeCliente::porQueNo($cliente);

        return $motivo === null
            ? Response::allow()
            : Response::deny($motivo);
    }
}
