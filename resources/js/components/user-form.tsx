import { Form, Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';

import InputError from '@/components/input-error';
import NuevoCliente, { type ClienteRapido } from '@/components/nuevo-cliente';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/*
| El formulario de una cuenta del panel, compartido por el alta y la edición.
|
| Uno solo para los dos porque las diferencias son dos —al crear no hay contraseña, y al
| editar vienen valores— y tenerlas juntas es lo que hace que no se separen. El servidor
| valida lo mismo en los dos caminos: ver GuardarUsuarioRequest.
|
| ⚠️ Al crear no se pide contraseña: la cuenta nace sin ninguna y la elige quien la va a
| usar, desde un enlace que le llega por correo. Eso además confirma que la casilla
| existe. Ver App\Support\InvitacionDeCuenta.
*/

export type RolDisponible = {
    id: number;
    nombre: string;
    /**
     * Si el rol exige tener un cliente atado. Son dos: el comercio `restringido` —para
     * saber qué pedidos ve— y la integración `cliente_api` —para saber a quién se le
     * factura—. Sale de `Rol::NECESITAN_CLIENTE`.
     */
    necesita_cliente: boolean;
    /** Si es la integración, que cambia qué significa el cliente y cómo se lo nombra. */
    es_integracion: boolean;
};

export type CuentaEditable = {
    id: number;
    name: string;
    email: string;
    iniciales: string | null;
    color: string | null;
    rol_id: number | null;
    cliente_asignado_id: number | null;
    comercio: string | null;
    /** Si todavía no eligió su contraseña, y por lo tanto no puede entrar. */
    espera_contrasena: boolean;
};

type Comercio = { id: number; nombre: string };

export default function UserForm({
    roles,
    usuario,
    action,
    method,
    horasDelEnlace,
    puedeCrearCliente,
}: {
    roles: RolDisponible[];
    usuario?: CuentaEditable;
    action: string;
    method: 'post' | 'patch';
    /** Cuánto vive el enlace del correo. Lo manda el servidor; sólo se usa en el alta. */
    horasDelEnlace?: number;
    /**
     * Si quien mira puede dar de alta un cliente. Lo contesta el servidor con la misma
     * política que aplica `ClienteController::crearRapido()`, así que el botón no aparece
     * donde el endpoint iba a contestar 403.
     */
    puedeCrearCliente: boolean;
}) {
    const [rolId, setRolId] = useState<number | null>(usuario?.rol_id ?? null);

    const rolElegido = roles.find((rol) => rol.id === rolId) ?? null;

    /*
    | ⚠️ Esto preguntaba por `es_comercio`, y el servidor sólo marcaba así a
    | `restringido`: para una cuenta de integración el campo del cliente NO SE DIBUJABA,
    | el alta viajaba sin él, y el validador —que sí lo exige— la rechazaba. Se apretaba
    | Guardar y no pasaba nada. Ahora los dos lados leen la misma lista:
    | `Rol::NECESITAN_CLIENTE`.
    */
    const necesitaCliente = rolElegido?.necesita_cliente === true;
    const esIntegracion = rolElegido?.es_integracion === true;

    return (
        <div className="space-y-6">
            <Form
                action={action}
                method={method}
                options={{ preserveScroll: true }}
                className="space-y-6"
            >
                {({ processing, errors }) => (
                    <>
                        <Card className="space-y-4 p-6">
                            <div className="grid gap-2">
                                <Label htmlFor="name">Nombre</Label>
                                <Input
                                    id="name"
                                    name="name"
                                    defaultValue={usuario?.name}
                                    required
                                    autoComplete="name"
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="email">Email</Label>
                                <Input
                                    id="email"
                                    name="email"
                                    type="email"
                                    defaultValue={usuario?.email}
                                    required
                                    autoComplete="off"
                                />
                                <InputError message={errors.email} />
                            </div>

                            {/*
                                Al crear NO hay campos de contraseña: la elige quien va a
                                usar la cuenta, desde un enlace que le llega por correo. El
                                servidor además la prohíbe en ese camino, así que agregar
                                los campos acá devolvería un error de validación y no una
                                contraseña puesta.

                                Las horas vienen del servidor —de la constante de
                                InvitacionDeCuenta— y no escritas acá, para que el texto no
                                quede diciendo un plazo que ya no es.
                            */}
                            {usuario === undefined ? (
                                <p className="text-muted-foreground text-sm">
                                    No hace falta una contraseña. Al guardar le
                                    mandamos un correo a esa dirección con un
                                    enlace para que elija la suya, y así queda
                                    confirmado que la casilla existe. El enlace
                                    vence en {horasDelEnlace} horas y se puede
                                    reenviar.
                                </p>
                            ) : (
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="grid gap-2">
                                        <Label htmlFor="password">
                                            Contraseña
                                        </Label>
                                        <Input
                                            id="password"
                                            name="password"
                                            type="password"
                                            autoComplete="new-password"
                                        />
                                        <p className="text-muted-foreground text-xs">
                                            Dejala en blanco para no cambiarla.
                                            Sólo para cuando alguien perdió el
                                            acceso y no puede recibir el correo.
                                        </p>
                                        <InputError message={errors.password} />
                                    </div>

                                    <div className="grid gap-2">
                                        <Label htmlFor="password_confirmation">
                                            Repetir contraseña
                                        </Label>
                                        <Input
                                            id="password_confirmation"
                                            name="password_confirmation"
                                            type="password"
                                            autoComplete="new-password"
                                        />
                                    </div>
                                </div>
                            )}
                        </Card>

                        <Card className="space-y-4 p-6">
                            <div className="grid gap-2">
                                <Label htmlFor="rol_id">Rol</Label>
                                <select
                                    id="rol_id"
                                    name="rol_id"
                                    required
                                    value={rolId ?? ''}
                                    onChange={(e) =>
                                        setRolId(
                                            e.target.value === ''
                                                ? null
                                                : Number(e.target.value),
                                        )
                                    }
                                    className="border-input bg-background h-9 rounded-md border px-3 text-sm"
                                >
                                    <option value="">Elegí un rol</option>
                                    {roles.map((rol) => (
                                        <option key={rol.id} value={rol.id}>
                                            {rol.nombre}
                                        </option>
                                    ))}
                                </select>
                                {/* ⚠️ El rol de administrador sólo aparece acá si quien mira
                                puede nombrarlo. El validador lo rechaza igual —SEC-4—,
                                pero ofrecer algo que después se niega es el botón que
                                siempre falla. */}
                                <InputError message={errors.rol_id} />
                            </div>

                            {necesitaCliente && (
                                <ElegirComercio
                                    nombreInicial={usuario?.comercio ?? null}
                                    idInicial={
                                        usuario?.cliente_asignado_id ?? null
                                    }
                                    esIntegracion={esIntegracion}
                                    puedeCrear={puedeCrearCliente}
                                    error={errors.cliente_asignado_id}
                                />
                            )}

                            {/*
                                ⚠️ La red: si el servidor rechaza por el cliente y el campo
                                NO está en pantalla, el error se muestra igual. Esa fue
                                exactamente la forma de la falla —el único lugar que
                                dibujaba este error vivía dentro del campo condicional, así
                                que cuando la condición estaba mal el rechazo era
                                invisible—. Mientras esto esté, el próximo desajuste entre
                                el formulario y el validador va a ser un mensaje y no un
                                botón que no hace nada.
                            */}
                            {!necesitaCliente && (
                                <InputError
                                    message={errors.cliente_asignado_id}
                                />
                            )}
                        </Card>

                        <Card className="space-y-4 p-6">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="grid gap-2">
                                    <Label htmlFor="iniciales">Iniciales</Label>
                                    <Input
                                        id="iniciales"
                                        name="iniciales"
                                        maxLength={2}
                                        defaultValue={usuario?.iniciales ?? ''}
                                    />
                                    <p className="text-muted-foreground text-xs">
                                        Dos letras, para el avatar.
                                    </p>
                                    <InputError message={errors.iniciales} />
                                </div>

                                <div className="grid gap-2">
                                    <Label htmlFor="color">Color</Label>
                                    <Input
                                        id="color"
                                        name="color"
                                        type="color"
                                        className="h-9 w-20 p-1"
                                        defaultValue={
                                            usuario?.color ?? '#64748b'
                                        }
                                    />
                                    <InputError message={errors.color} />
                                </div>
                            </div>
                        </Card>

                        <div className="flex items-center gap-3">
                            <Button type="submit" disabled={processing}>
                                Guardar
                            </Button>
                            <Button asChild variant="ghost">
                                <Link href="/panel/users">Cancelar</Link>
                            </Button>
                        </div>
                    </>
                )}
            </Form>

            {/*
                El reenvío va FUERA del formulario de arriba: es su propio POST, y un
                formulario dentro de otro no es HTML válido.
            */}
            {usuario?.espera_contrasena === true && (
                <ReenviarInvitacion id={usuario.id} email={usuario.email} />
            )}
        </div>
    );
}

/**
 * El aviso de que la cuenta todavía no eligió su contraseña, con el botón para reenviarle
 * el correo.
 *
 * Aparece sólo mientras la cuenta no tiene contraseña, que es lo único que el enlace del
 * correo puede resolver. Una vez que la tiene, el camino es «Olvidé mi contraseña»: lo
 * decide el servidor igual, esto es para no ofrecer un botón que después se niega.
 */
function ReenviarInvitacion({ id, email }: { id: number; email: string }) {
    return (
        <Card className="space-y-3 p-6">
            <p className="text-sm font-medium">
                Esta cuenta todavía no eligió su contraseña, así que no puede
                entrar.
            </p>
            <p className="text-muted-foreground text-sm">
                Le mandamos un correo a {email} con el enlace para elegirla. Si
                se le venció o no le llegó, reenviálo.
            </p>
            <Form action={`/panel/users/${id}/invitacion`} method="post">
                {({ processing }) => (
                    <Button
                        type="submit"
                        variant="outline"
                        disabled={processing}
                    >
                        Reenviar el correo
                    </Button>
                )}
            </Form>
        </Card>
    );
}

/**
 * El cliente al que queda atada la cuenta.
 *
 * Se busca contra el servidor en lugar de mandar los 11.057 clientes en la página, y los
 * resultados traen el número además del nombre: hay nombres repetidos entre los clientes
 * y una lista con tres «Dasani SAS» no dice a cuál se apunta.
 *
 * ⚠️ **El texto cambia con el rol porque la cosa cambia con el rol**: para un comercio es
 * qué pedidos ve, para una integración es a quién se le factura. Una sola etiqueta tendría
 * que mentir en uno de los dos. Es la misma distinción que hace el formulario de /admin.
 */
function ElegirComercio({
    nombreInicial,
    idInicial,
    esIntegracion,
    puedeCrear,
    error,
}: {
    nombreInicial: string | null;
    idInicial: number | null;
    esIntegracion: boolean;
    puedeCrear: boolean;
    error?: string;
}) {
    const [elegido, setElegido] = useState<Comercio | null>(
        idInicial !== null && nombreInicial !== null
            ? { id: idInicial, nombre: nombreInicial }
            : null,
    );
    const [buscado, setBuscado] = useState('');
    const [encontrados, setEncontrados] = useState<Comercio[]>([]);

    useEffect(() => {
        if (buscado.trim() === '') {
            setEncontrados([]);

            return;
        }

        // Un respiro antes de preguntar: si no, se dispara una consulta por tecla.
        const espera = setTimeout(() => {
            void fetch(
                `/panel/users/comercios?q=${encodeURIComponent(buscado)}`,
                { headers: { Accept: 'application/json' } },
            )
                .then((r) => (r.ok ? r.json() : []))
                .then((datos: Comercio[]) => setEncontrados(datos))
                .catch(() => setEncontrados([]));
        }, 300);

        return () => clearTimeout(espera);
    }, [buscado]);

    return (
        <div className="grid gap-2">
            <Label htmlFor="buscar-comercio">
                {esIntegracion
                    ? 'Cliente al que se le factura'
                    : 'Comercio que ve'}
            </Label>

            <input
                type="hidden"
                name="cliente_asignado_id"
                value={elegido?.id ?? ''}
            />

            {elegido !== null ? (
                <div className="flex items-center gap-3">
                    <span className="text-sm font-medium">
                        {elegido.nombre}
                    </span>
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        onClick={() => setElegido(null)}
                    >
                        Cambiar
                    </Button>
                </div>
            ) : (
                <>
                    <div className="flex items-center gap-2">
                        <Input
                            id="buscar-comercio"
                            value={buscado}
                            onChange={(e) => setBuscado(e.target.value)}
                            placeholder="Buscá por número o por nombre"
                            autoComplete="off"
                        />

                        {/*
                            ⚠️ El cliente puede no existir todavía, y hasta acá eso era un
                            callejón sin salida: la cuenta no se puede guardar sin él, así
                            que había que irse a Clientes, darlo de alta y volver a empezar
                            el formulario. Es el mismo motivo por el que el alta de pedidos
                            tiene este botón. Usa el mismo endpoint y el mismo diálogo.
                        */}
                        {puedeCrear && (
                            <NuevoCliente
                                alCrear={(cliente: ClienteRapido) => {
                                    setElegido({
                                        id: cliente.id,
                                        // Con el número, como lo muestra el buscador: hay
                                        // nombres repetidos entre los clientes.
                                        nombre:
                                            'N° ' +
                                            cliente.numero +
                                            ' · ' +
                                            cliente.nombre,
                                    });
                                    setBuscado('');
                                }}
                                descripcion={
                                    esIntegracion
                                        ? 'Queda como el cliente al que se le facturan los pedidos de esta integración.'
                                        : 'Queda como el comercio cuyos pedidos ve esta cuenta.'
                                }
                            />
                        )}
                    </div>
                    {encontrados.length > 0 && (
                        <ul className="divide-y rounded-md border">
                            {encontrados.map((comercio) => (
                                <li key={comercio.id}>
                                    <button
                                        type="button"
                                        className="hover:bg-muted w-full px-3 py-2 text-left text-sm"
                                        onClick={() => {
                                            setElegido(comercio);
                                            setBuscado('');
                                        }}
                                    >
                                        {comercio.nombre}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </>
            )}

            <p className="text-muted-foreground text-xs">
                {esIntegracion
                    ? 'Los pedidos que este tercero cargue por la API se le imputan a este cliente.'
                    : 'Los pedidos que esta cuenta puede ver son los de este comercio.'}
            </p>

            <InputError message={error} />
        </div>
    );
}
