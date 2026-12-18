<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Http\Requests\Panel\GuardarUsuarioRequest;
use App\Models\Cliente;
use App\Models\Rol;
use App\Models\User;
use App\Support\InvitacionDeCuenta;
use App\Support\Momento;
use App\Support\NumeroBuscado;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Las cuentas del panel.
 *
 * Es la pantalla de Usuarios del menú lateral viejo. Muestra sólo los cuatro roles que
 * usan el panel o la API —`Rol::DEL_PANEL`—, como hacía aquélla: las 1.832 cuentas de
 * cadete y las 7.342 de la app no se administran desde acá.
 *
 * ⚠️ Lo que viaja al frontend es una lista explícita de campos y no el modelo. `users`
 * tiene `codigo_de_verificacion` —con el que se le cambia la contraseña a cualquiera,
 * SEC-10—, el secreto del segundo factor y el hash. Mandar el modelo entero es la forma
 * de SEC-14: el servidor manda todo lo que tiene y confía en que el cliente no mire.
 *
 * ⚠️ Quién puede qué lo decide `UserPolicy`, y el listado pregunta lo mismo que el
 * controlador aplica. En el sistema viejo el botón de borrar se dibujaba para todos y un
 * empleado recibía 403 al apretarlo.
 */
class UserController extends Controller
{
    /**
     * Qué cuentas muestra el filtro. La primera es la que viene puesta.
     *
     * @var list<string>
     */
    public const ESTADOS = ['activas', 'de_baja', 'todas'];

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', User::class);

        $estado = $request->string('estado')->value();

        // Cualquier otra cosa es «activas»: el filtro viaja en la URL y no hay por qué
        // contestar un 500 a quien la escribió a mano.
        if (! in_array($estado, self::ESTADOS, true)) {
            $estado = self::ESTADOS[0];
        }

        $usuarios = User::query()
            ->with(['rol:id,rol,display_rol', 'clienteAsignado:id,numero,nombre_mostrado'])
            // ⚠️ Sin esto el listado sólo muestra las activas, y una cuenta dada de baja
            // no se podía ni encontrar: la única señal era que desaparecía. Son 34 de
            // las 64 cuentas del panel.
            ->when($estado === 'de_baja', fn (Builder $q) => $q->onlyTrashed())
            ->when($estado === 'todas', fn (Builder $q) => $q->withTrashed())
            ->whereHas('rol', fn (Builder $rol) => $rol->whereIn('rol', Rol::DEL_PANEL))
            ->orderBy('name')
            ->paginate(10)
            // Para que el filtro sobreviva al paginador.
            ->withQueryString()
            ->through(fn (User $usuario): array => [
                'id' => $usuario->id,
                'name' => $usuario->name,
                'email' => $usuario->email,
                'iniciales' => $usuario->iniciales,
                'color' => $usuario->color,
                'rol' => $usuario->rol?->display_rol,
                'comercio' => $usuario->clienteAsignado?->nombre_mostrado,
                // Si todavía no eligió su contraseña, y por lo tanto no puede entrar. El
                // listado lo muestra para que no haya que abrir la cuenta para saberlo.
                'espera_contrasena' => $usuario->esperaContrasena(),
                // Cuándo se la dio de baja, o null si está en servicio. Es lo que distingue
                // las filas cuando el filtro está en «todas».
                'baja' => Momento::fecha($usuario->deleted_at),
                /*
                | Las mismas preguntas que hace el controlador antes de escribir.
                |
                | ⚠️ Editar y dar de baja se apagan en una cuenta ya dada de baja, y no es
                | sólo que no tenga sentido: el binding de `users/{user}/edit` no lleva
                | `withTrashed()`, así que ese botón llevaría a un 404. Lo único que se
                | ofrece sobre una baja es restaurarla.
                */
                'puede_editarse' => ! $usuario->trashed()
                    && ($request->user()?->can('update', $usuario) ?? false),
                'puede_borrarse' => ! $usuario->trashed()
                    && ($request->user()?->can('delete', $usuario) ?? false),
                'puede_restaurarse' => $usuario->trashed()
                    && ($request->user()?->can('restore', $usuario) ?? false),
            ]);

        return Inertia::render('users/index', [
            'usuarios' => $usuarios,
            'filtros' => ['estado' => $estado],
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', User::class);

        return Inertia::render('users/create', [
            'roles' => $this->roles(),
            'puede_crear_cliente' => $this->puedeCrearCliente(),
            // El formulario avisa que la contraseña se elige por correo y dice en cuántas
            // horas vence el enlace. El plazo viaja desde la constante para que el texto
            // no quede diciendo uno que ya no es.
            'horas_del_enlace' => InvitacionDeCuenta::VIGENCIA_EN_HORAS,
        ]);
    }

    public function store(GuardarUsuarioRequest $request): RedirectResponse
    {
        $this->authorize('create', User::class);

        $usuario = new User;
        $this->guardar($usuario, $request);

        /*
        | La cuenta nace sin contraseña y el correo es lo que la completa: quien la va a
        | usar elige la suya desde el enlace. Ver App\Support\InvitacionDeCuenta.
        |
        | ⚠️ El aviso va a la cola, así que esto no espera al servidor de correo ni falla
        | si está caído: la cuenta queda creada igual y el envío se reintenta. El precio es
        | que hace falta el worker corriendo para que el correo salga, y que acá no se
        | puede saber si llegó. De ahí el «Le mandamos»: el reenvío está en la pantalla de
        | la cuenta.
        */
        InvitacionDeCuenta::enviar($usuario);

        return to_route('panel.users.index')
            ->with('success', 'Cuenta creada. Le mandamos un correo a '.$usuario->email.' para que elija su contraseña.');
    }

    public function edit(User $user): Response
    {
        $this->authorize('update', $user);

        return Inertia::render('users/edit', [
            'roles' => $this->roles(),
            'puede_crear_cliente' => $this->puedeCrearCliente(),
            'usuario' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'iniciales' => $user->iniciales,
                'color' => $user->color,
                'rol_id' => $user->rol_id,
                'cliente_asignado_id' => $user->cliente_asignado_id,
                'comercio' => $user->clienteAsignado?->nombre_mostrado,
                // Para ofrecer el reenvío del correo sólo cuando sirve de algo.
                'espera_contrasena' => $user->esperaContrasena(),
            ],
        ]);
    }

    public function update(GuardarUsuarioRequest $request, User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        $this->guardar($user, $request);

        return to_route('panel.users.index')
            ->with('success', 'Cuenta actualizada.');
    }

    /**
     * Vuelve a mandar el correo con el que la cuenta elige su contraseña.
     *
     * Hace falta porque el enlace vence —48 horas— y porque un correo se pierde. Pide lo
     * mismo que editar la cuenta: quien no puede tocarla tampoco puede mandarle un enlace
     * para entrar a ella.
     *
     * ⚠️ Sólo si la cuenta sigue sin contraseña. Una vez que la tiene, este enlace no
     * abriría nada —el controlador de la invitación lo rechaza—, así que ofrecerlo sería
     * mandar un correo que no sirve. Quien ya tiene contraseña y la perdió usa «olvidé mi
     * contraseña», que es un circuito distinto y con otra vigencia.
     */
    public function reenviarInvitacion(User $user): RedirectResponse
    {
        $this->authorize('update', $user);

        abort_unless(
            $user->esperaContrasena(),
            403,
            'Esa cuenta ya tiene contraseña. Para cambiarla, que use «Olvidé mi contraseña».',
        );

        InvitacionDeCuenta::enviar($user);

        return back()->with(
            'success',
            'Le reenviamos el correo a '.$user->email.'. El enlace vence en '
                .InvitacionDeCuenta::VIGENCIA_EN_HORAS.' horas.',
        );
    }

    public function destroy(User $user): RedirectResponse
    {
        $this->authorize('delete', $user);

        // Baja lógica, como todo en el sistema. La cuenta deja de poder entrar aunque
        // conserve una sesión: el proveedor de Eloquent no devuelve filas borradas.
        $user->delete();

        return to_route('panel.users.index')
            ->with('success', 'Cuenta dada de baja.');
    }

    /**
     * Volver a poner en servicio una cuenta dada de baja.
     *
     * Es la otra mitad de `destroy()`, y hasta ahora no estaba: una cuenta dada de baja por
     * error sólo volvía desde /admin o a mano en la base. Pide lo mismo que la baja —sólo
     * un administrador—, porque es la operación inversa.
     *
     * ⚠️ La ruta lleva `withTrashed()` o el binding no encuentra nada: por definición la
     * cuenta está dada de baja.
     *
     * ⚠️ Y vuelve al listado filtrado por bajas, no al listado a secas: es de donde se
     * viene, y después de restaurar una quedan las otras.
     */
    public function restaurar(User $user): RedirectResponse
    {
        $this->authorize('restore', $user);

        // Una cuenta en servicio no se restaura: `restore()` no haría nada y el mensaje de
        // éxito mentiría.
        abort_unless($user->trashed(), 404);

        $user->restore();

        return to_route('panel.users.index', ['estado' => 'de_baja'])
            ->with('success', 'Cuenta restaurada. '.$user->email.' vuelve a poder entrar.');
    }

    /**
     * Escribe los campos que esta pantalla edita, uno por uno.
     *
     * ⚠️ Asignación explícita y no `fill($request->all())`. En el sistema viejo la
     * edición llenaba el modelo con todo lo que viniera en el formulario, y como `rol_id`
     * y `password` están en el `fillable` de User alcanzaba con agregar un campo al
     * cuerpo para volverse administrador o para guardar una contraseña sin hashear. Ver
     * SEC-4.
     */
    protected function guardar(User $usuario, GuardarUsuarioRequest $request): void
    {
        $usuario->name = $request->string('name')->value();
        $usuario->email = $request->string('email')->value();
        $usuario->rol_id = $request->integer('rol_id');
        $usuario->iniciales = $request->input('iniciales');
        $usuario->color = $request->input('color');

        // Lo necesitan un comercio —para saber qué pedidos ve— y una integración —para saber
        // a quién se le factura—. En los demás roles la columna vuelve a null, así que
        // cambiar de rol no deja el vínculo viejo colgado.
        $usuario->cliente_asignado_id = $request->necesitaClienteAsignado()
            ? $request->integer('cliente_asignado_id')
            : null;

        /*
        | Sólo al editar, y sólo si viene algo: en blanco significa «no la toques». El cast
        | `hashed` del modelo la encripta.
        |
        | ⚠️ Al crear NO se escribe ninguna: la elige quien va a usar la cuenta, desde el
        | enlace del correo. El validador además la prohíbe en ese camino —ver
        | GuardarUsuarioRequest—, así que esto no puede escribirla aunque alguien agregue
        | el campo al cuerpo del POST. Son dos puertas para lo mismo a propósito.
        */
        if ($usuario->exists && $request->filled('password')) {
            $usuario->password = $request->string('password')->value();
        }

        $usuario->save();
    }

    /**
     * Los roles que esta pantalla ofrece.
     *
     * ⚠️ El de administrador sólo aparece si quien mira puede nombrarlo. No es
     * decoración: el validador lo rechaza igual —SEC-4—, pero ofrecer una opción que
     * después se niega es el botón que siempre falla.
     *
     * ⚠️ **`necesita_cliente` sale de `Rol::NECESITAN_CLIENTE`, no de una comparación
     * escrita acá.** Esto decía `$rol->rol === Rol::RESTRINGIDO`, y el formulario dibuja el
     * campo del cliente según este dato: para una cuenta de integración el campo no existía,
     * el alta viajaba sin él, el validador la rechazaba por obligatorio y el error volvía a
     * un campo que no estaba en la pantalla. Se apretaba Guardar y no pasaba nada.
     *
     * @return array<int, array{id: int, nombre: string, necesita_cliente: bool, es_integracion: bool}>
     */
    protected function roles(): array
    {
        $puedeNombrarAdmin = request()->user()?->can('asignarRolDeAdmin', User::class) ?? false;

        return Rol::query()
            ->whereIn('rol', Rol::DEL_PANEL)
            ->when(! $puedeNombrarAdmin, fn (Builder $q) => $q->where('rol', '!=', Rol::ADMIN))
            ->orderBy('display_rol')
            ->get()
            ->map(fn (Rol $rol): array => [
                'id' => $rol->id,
                'nombre' => $rol->display_rol,
                'necesita_cliente' => in_array($rol->rol, Rol::NECESITAN_CLIENTE, true),
                // Para que la etiqueta diga lo que el campo significa en cada rol: qué
                // pedidos ve un comercio, a quién se le factura una integración. Es la
                // misma distinción que hace el formulario de /admin.
                'es_integracion' => $rol->rol === Rol::CLIENTE_API,
            ])
            ->all();
    }

    /**
     * Si quien mira puede dar de alta un cliente desde este formulario.
     *
     * ⚠️ **Es la misma pregunta que aplica `ClienteController::crearRapido()`**, y por eso
     * se pregunta acá y no se da por sentada: hoy los dos permisos coinciden —admin y
     * empleado en los dos lados—, así que el botón se dibuja siempre. El día que alguno de
     * los dos se recorte, esto es la diferencia entre un botón que no está y uno que
     * contesta 403.
     */
    protected function puedeCrearCliente(): bool
    {
        return request()->user()?->can('create', Cliente::class) ?? false;
    }

    /**
     * Los comercios que se pueden asignar a una cuenta `restringido`.
     *
     * Se buscan contra el servidor y no se mandan los 11.057 en la página: el formulario
     * pide los que coinciden con lo que se escribe. Es público porque es su propia ruta.
     */
    public function comercios(): JsonResponse
    {
        $this->authorize('create', User::class);

        $buscado = trim((string) request()->string('q'));

        $encontrados = Cliente::query()
            ->when($buscado !== '', fn (Builder $q) => $q->where(
                function (Builder $w) use ($buscado): void {
                    $w->where('nombre_mostrado', 'ilike', '%'.$buscado.'%');

                    // ⚠️ Por número SÓLO si lo que se escribió es un número, y uno que
                    // pueda ser un número de cliente. Antes esto era un
                    // `orWhere('numero', (int) $buscado)` suelto, y `(int)` sobre un texto
                    // da 0: buscar «farmacia» traía además al cliente número 0, que es un
                    // banco. Un resultado de más en una lista de la que se elige a quién
                    // le va a ver los pedidos una cuenta. Lo del tamaño está en
                    // App\Support\NumeroBuscado.
                    if (($numero = NumeroBuscado::deTexto($buscado)) !== null) {
                        $w->orWhere('numero', $numero);
                    }
                },
            ))
            ->orderBy('nombre_mostrado')
            ->limit(20)
            ->get(['id', 'numero', 'nombre_mostrado'])
            // Con el número además del nombre: hay nombres repetidos entre los clientes.
            ->map(fn (Cliente $cliente): array => [
                'id' => $cliente->id,
                'nombre' => 'N° '.$cliente->numero.' · '.$cliente->nombre_mostrado,
            ])
            ->all();

        return response()->json($encontrados);
    }
}
