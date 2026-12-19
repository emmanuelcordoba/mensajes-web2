import { Head } from '@inertiajs/react';

import Heading from '@/components/heading';
import UserForm, {
    type CuentaEditable,
    type RolDisponible,
} from '@/components/user-form';

export default function UsuariosEdit({
    roles,
    usuario,
    puede_crear_cliente,
}: {
    roles: RolDisponible[];
    usuario: CuentaEditable;
    /** Si quien mira puede dar de alta un cliente sin salir de acá. */
    puede_crear_cliente: boolean;
}) {
    return (
        <>
            <Head title={usuario.name} />

            <div className="max-w-3xl p-4">
                <Heading
                    title={usuario.name}
                    description="La contraseña sólo cambia si escribís una nueva."
                />

                <UserForm
                    roles={roles}
                    usuario={usuario}
                    action={`/panel/users/${usuario.id}`}
                    method="patch"
                    puedeCrearCliente={puede_crear_cliente}
                />
            </div>
        </>
    );
}

UsuariosEdit.layout = {
    breadcrumbs: [{ title: 'Usuarios', href: '/panel/users' }],
};
