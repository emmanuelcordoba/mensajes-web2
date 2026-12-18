import { UserPlus } from 'lucide-react';
import { useState } from 'react';

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/*
| Dar de alta un cliente sin salir de la pantalla en la que se está.
|
| ⚠️ Existe por un motivo concreto, y es el que dice su nombre en el panel viejo
| —`modalAltaCliente`—: si para cargar un cliente nuevo hay que irse de la pantalla, lo que
| se estaba tipeando se pierde. Por eso el servidor contesta el cliente creado y no una
| redirección: quien lo pidió lo usa y sigue donde estaba. Ver
| `ClienteController::crearRapido()`.
|
| ⚠️ **Vive acá, compartido, y no dentro de una pantalla.** Lo usan el alta de pedidos y el
| alta de una cuenta del panel, y son la misma operación con el mismo endpoint: dos copias
| del formulario se habrían separado en los campos o en los mensajes. Es lo mismo que pasó
| del lado del servidor, donde el sistema viejo tenía dos altas distintas —`ajax/clientes/store`
| y `ClienteController@store`— con validaciones que no coincidían.
|
| ⚠️ **El número no se pide**: lo asigna `clientes_numero_seq`. El modal viejo lo precargaba
| con una sugerencia que el empleado podía reescribir, y entonces la secuencia no avanzaba.
*/

/** El cliente que contesta `POST /panel/clientes/rapido`. */
export type ClienteRapido = {
    id: number;
    numero: number;
    nombre: string;
    direccion: string;
    telefono: string;
    responsable: string | null;
};

export default function NuevoCliente({
    alCrear,
    descripcion,
    etiqueta = 'Nuevo cliente',
}: {
    /** Qué hacer con el cliente recién creado. */
    alCrear: (cliente: ClienteRapido) => void;
    /**
     * Qué pasa con él una vez creado, dicho en la pantalla que lo pide: no es lo mismo
     * quedar cargado en un pedido que quedar atado a una cuenta.
     */
    descripcion: string;
    etiqueta?: string;
}) {
    const [abierto, setAbierto] = useState(false);
    const [errores, setErrores] = useState<Record<string, string[]>>({});
    const [guardando, setGuardando] = useState(false);

    const guardar = (evento: React.FormEvent<HTMLFormElement>) => {
        evento.preventDefault();
        setGuardando(true);
        setErrores({});

        const formulario = evento.currentTarget;

        void fetch('/panel/clientes/rapido', {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: new FormData(formulario),
        })
            .then(async (respuesta) => {
                const datos = await respuesta.json();

                if (respuesta.status === 422) {
                    setErrores(datos.errors ?? {});

                    return;
                }

                if (!respuesta.ok) {
                    throw new Error(String(respuesta.status));
                }

                formulario.reset();
                setAbierto(false);
                alCrear(datos as ClienteRapido);
            })
            .catch(() =>
                setErrores({
                    nombre: ['No se pudo crear el cliente. Probá de nuevo.'],
                }),
            )
            .finally(() => setGuardando(false));
    };

    return (
        <Dialog open={abierto} onOpenChange={setAbierto}>
            <DialogTrigger asChild>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    className="h-7"
                >
                    <UserPlus className="size-3.5" />
                    {etiqueta}
                </Button>
            </DialogTrigger>

            <DialogContent className="sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Nuevo cliente</DialogTitle>
                    <DialogDescription>
                        El número se lo asigna el sistema al guardar.{' '}
                        {descripcion}
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={guardar} className="grid gap-3">
                    <div className="grid gap-1">
                        <Label htmlFor="rapido-nombre">Nombre</Label>
                        <Input
                            id="rapido-nombre"
                            name="nombre"
                            required
                            maxLength={255}
                        />
                        <InputError message={errores.nombre?.[0]} />
                    </div>

                    <div className="grid gap-1">
                        <Label htmlFor="rapido-direccion">Dirección</Label>
                        <Input
                            id="rapido-direccion"
                            name="direccion"
                            required
                            maxLength={255}
                        />
                        <InputError message={errores.direccion?.[0]} />
                    </div>

                    <div className="grid gap-1">
                        <Label htmlFor="rapido-telefono">Teléfono</Label>
                        <Input
                            id="rapido-telefono"
                            name="telefono"
                            type="tel"
                            required
                            maxLength={20}
                        />
                        <InputError message={errores.telefono?.[0]} />
                    </div>

                    <div className="grid gap-1">
                        <Label htmlFor="rapido-responsable">
                            Nombre del empleado (opcional)
                        </Label>
                        <Input
                            id="rapido-responsable"
                            name="nombre_empleado"
                            maxLength={255}
                        />
                        <InputError message={errores.nombre_empleado?.[0]} />
                    </div>

                    <div className="flex justify-end">
                        <Button type="submit" disabled={guardando}>
                            Guardar
                        </Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    );
}
