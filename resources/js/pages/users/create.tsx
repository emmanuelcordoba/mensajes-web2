import { Head } from '@inertiajs/react';

import Heading from '@/components/heading';
import UserForm, { type RolDisponible } from '@/components/user-form';

export default function UsuariosCreate({
    roles,
    horas_del_enlace,
    puede_crear_cliente,
}: {
    roles: RolDisponible[];
    /** Cuánto vive el enlace del correo, desde la constante de InvitacionDeCuenta. */
    horas_del_enlace: number;
    /** Si quien mira puede dar de alta un cliente sin salir de acá. */
    puede_crear_cliente: boolean;
}) {
    return (
        <>
            <Head title="Nuevo usuario" />

            <div className="max-w-3xl p-4">
                <Heading
                    title="Nuevo usuario"
                    description="La cuenta con la que alguien entra al panel. No se le pone contraseña: la elige quien la va a usar."
                />

                <UserForm
                    roles={roles}
                    action="/panel/users"
                    method="post"
                    horasDelEnlace={horas_del_enlace}
                    puedeCrearCliente={puede_crear_cliente}
                />
            </div>
        </>
    );
}

UsuariosCreate.layout = {
    breadcrumbs: [
        { title: 'Usuarios', href: '/panel/users' },
        { title: 'Nuevo', href: '/panel/users/create' },
    ],
};
