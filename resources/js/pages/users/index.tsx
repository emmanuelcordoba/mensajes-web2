import { Form, Head, Link, router } from '@inertiajs/react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';

/*
| Las cuentas del panel.
|
| Es la pantalla de Usuarios del menú lateral viejo, con sus mismas columnas. Muestra
| sólo los cuatro roles que usan el panel o la API: las cuentas de cadete y las de la app
| no se administran desde acá.
|
| ⚠️ Los botones de editar y borrar se dibujan según lo que dice el servidor en
| `puede_editarse` y `puede_borrarse`, que es la misma política que aplica el controlador.
| En el sistema viejo el de borrar se dibujaba para todos y un empleado recibía 403 al
| apretarlo.
|
| ⚠️ **El filtro no es un adorno: sin él una cuenta dada de baja no se podía encontrar.**
| La baja es lógica, así que la cuenta desaparecía del listado y la única manera de verla
| era /admin o la base. Son 34 de las 64 cuentas del panel. Y encontrarla es la mitad:
| sobre una baja lo único que se ofrece es restaurarla.
*/

/** Lo que ofrece el desplegable. Las claves son las de `UserController::ESTADOS`. */
const ESTADOS: Record<string, string> = {
    activas: 'Activas',
    de_baja: 'Dadas de baja',
    todas: 'Todas',
};

type CuentaEnLista = {
    id: number;
    name: string;
    email: string;
    iniciales: string | null;
    color: string | null;
    rol: string | null;
    comercio: string | null;
    /** Si todavía no eligió su contraseña, y por lo tanto no puede entrar. */
    espera_contrasena: boolean;
    /** Cuándo se la dio de baja, o null si está en servicio. */
    baja: string | null;
    puede_editarse: boolean;
    puede_borrarse: boolean;
    puede_restaurarse: boolean;
};

type Paginado<T> = {
    data: T[];
    links: { url: string | null; label: string; active: boolean }[];
    total: number;
    from: number | null;
    to: number | null;
};

export default function UsuariosIndex({
    usuarios,
    filtros,
}: {
    usuarios: Paginado<CuentaEnLista>;
    filtros: { estado: string };
}) {
    // La columna de baja sólo aparece donde dice algo: en «activas» sería una columna de
    // guiones.
    const muestraLaBaja = filtros.estado !== 'activas';

    return (
        <>
            <Head title="Usuarios" />

            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <div className="flex items-center justify-between gap-4">
                    <h1 className="text-xl font-semibold tracking-tight">
                        Usuarios
                    </h1>

                    <div className="flex items-center gap-3">
                        <span className="text-muted-foreground text-sm">
                            {usuarios.from ?? 0}–{usuarios.to ?? 0} de{' '}
                            {usuarios.total}
                        </span>
                        <Button asChild size="sm">
                            <Link href="/panel/users/create">
                                Nuevo usuario
                            </Link>
                        </Button>
                    </div>
                </div>

                <Card className="p-4">
                    <label className="flex items-center gap-2 text-sm">
                        <span className="text-muted-foreground">Mostrar</span>
                        {/* Un solo campo, así que navega al elegir en vez de pedir
                            un botón de «Buscar» que habría que apretar siempre. */}
                        <select
                            name="estado"
                            value={filtros.estado}
                            onChange={(e) =>
                                router.get('/panel/users', {
                                    estado: e.currentTarget.value,
                                })
                            }
                            className="border-input bg-background h-9 rounded-md border px-3 text-sm"
                        >
                            {Object.entries(ESTADOS).map(([valor, texto]) => (
                                <option key={valor} value={valor}>
                                    {texto}
                                </option>
                            ))}
                        </select>
                    </label>
                </Card>

                <Card className="overflow-hidden p-0">
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/50 text-muted-foreground text-left">
                                <tr>
                                    <th className="px-4 py-3 font-medium">
                                        Nombre
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Email
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Rol
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Comercio
                                    </th>
                                    <th className="px-4 py-3 font-medium">
                                        Iniciales
                                    </th>
                                    {muestraLaBaja && (
                                        <th className="px-4 py-3 font-medium">
                                            Baja
                                        </th>
                                    )}
                                    <th className="px-4 py-3 text-right font-medium">
                                        Acción
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {usuarios.data.length === 0 && (
                                    <tr>
                                        <td
                                            colSpan={muestraLaBaja ? 7 : 6}
                                            className="text-muted-foreground px-4 py-8 text-center"
                                        >
                                            {filtros.estado === 'de_baja'
                                                ? 'No hay cuentas dadas de baja.'
                                                : 'No hay cuentas para mostrar.'}
                                        </td>
                                    </tr>
                                )}

                                {usuarios.data.map((cuenta) => (
                                    <tr
                                        key={cuenta.id}
                                        className="border-b last:border-0"
                                    >
                                        <td className="px-4 py-3">
                                            {cuenta.name}
                                        </td>
                                        <td className="px-4 py-3">
                                            {cuenta.email}
                                            {/* Una cuenta que nunca eligió su
                                                contraseña no puede entrar, y desde
                                                acá no se notaría. El reenvío del
                                                correo está en su pantalla. */}
                                            {cuenta.espera_contrasena && (
                                                <Badge
                                                    variant="outline"
                                                    className="ml-2 align-middle"
                                                >
                                                    Sin contraseña
                                                </Badge>
                                            )}
                                        </td>
                                        <td className="px-4 py-3">
                                            {cuenta.rol ? (
                                                <Badge variant="secondary">
                                                    {cuenta.rol}
                                                </Badge>
                                            ) : (
                                                <span className="text-muted-foreground">
                                                    Sin rol
                                                </span>
                                            )}
                                        </td>
                                        <td className="text-muted-foreground px-4 py-3">
                                            {cuenta.comercio ?? '—'}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Iniciales cuenta={cuenta} />
                                        </td>
                                        {muestraLaBaja && (
                                            <td className="px-4 py-3">
                                                {cuenta.baja ? (
                                                    <Badge variant="destructive">
                                                        {cuenta.baja}
                                                    </Badge>
                                                ) : (
                                                    <span className="text-muted-foreground">
                                                        En servicio
                                                    </span>
                                                )}
                                            </td>
                                        )}
                                        <td className="px-4 py-3">
                                            <div className="flex items-center justify-end gap-2">
                                                {cuenta.puede_editarse && (
                                                    <Button
                                                        asChild
                                                        size="sm"
                                                        variant="outline"
                                                    >
                                                        <Link
                                                            href={`/panel/users/${cuenta.id}/edit`}
                                                        >
                                                            Editar
                                                        </Link>
                                                    </Button>
                                                )}

                                                {cuenta.puede_restaurarse && (
                                                    <Form
                                                        action={`/panel/users/${cuenta.id}/restaurar`}
                                                        method="patch"
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                        onBefore={() =>
                                                            confirm(
                                                                `Se restaura la cuenta de ${cuenta.name}. Vuelve a poder entrar. ¿Seguir?`,
                                                            )
                                                        }
                                                    >
                                                        {({ processing }) => (
                                                            <Button
                                                                type="submit"
                                                                size="sm"
                                                                variant="secondary"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                Restaurar
                                                            </Button>
                                                        )}
                                                    </Form>
                                                )}

                                                {cuenta.puede_borrarse && (
                                                    <Form
                                                        action={`/panel/users/${cuenta.id}`}
                                                        method="delete"
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                        onBefore={() =>
                                                            confirm(
                                                                `Se da de baja la cuenta de ${cuenta.name}. Deja de poder entrar. ¿Seguir?`,
                                                            )
                                                        }
                                                    >
                                                        {({ processing }) => (
                                                            <Button
                                                                type="submit"
                                                                size="sm"
                                                                variant="destructive"
                                                                disabled={
                                                                    processing
                                                                }
                                                            >
                                                                Dar de baja
                                                            </Button>
                                                        )}
                                                    </Form>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Card>

                {usuarios.links.length > 3 && (
                    <nav className="flex flex-wrap items-center gap-1">
                        {usuarios.links.map((link, i) =>
                            link.url === null ? (
                                <span
                                    key={i}
                                    className="text-muted-foreground px-3 py-1.5 text-sm"
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ) : (
                                <Link
                                    key={i}
                                    href={link.url}
                                    className={`rounded-md px-3 py-1.5 text-sm ${
                                        link.active
                                            ? 'bg-primary text-primary-foreground'
                                            : 'hover:bg-muted'
                                    }`}
                                    dangerouslySetInnerHTML={{
                                        __html: link.label,
                                    }}
                                />
                            ),
                        )}
                    </nav>
                )}
            </div>
        </>
    );
}

/** Las dos letras del avatar, con su color si lo tiene. */
function Iniciales({ cuenta }: { cuenta: CuentaEnLista }) {
    if (!cuenta.iniciales) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span
            className="inline-flex size-7 items-center justify-center rounded-full text-xs font-medium"
            style={
                cuenta.color
                    ? { backgroundColor: cuenta.color, color: '#fff' }
                    : undefined
            }
        >
            {cuenta.iniciales}
        </span>
    );
}

UsuariosIndex.layout = {
    breadcrumbs: [{ title: 'Usuarios', href: '/panel/users' }],
};
