import { Form, Head } from '@inertiajs/react';

import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

/*
| La pantalla a la que lleva el correo de una cuenta nueva: elegir la contraseña.
|
| ⚠️ El formulario publica contra `url`, que es la MISMA dirección firmada que se abrió, y
| no contra una ruta armada acá. La firma la hace el servidor y cubre la query entera; si
| el formulario apuntara a `/invitacion/5` sin la firma, el middleware `signed` lo
| rechazaría. Ver App\Http\Controllers\Auth\ElegirContrasenaController.
|
| No pide la contraseña actual porque no hay ninguna: la cuenta nace sin contraseña y esto
| es lo que la completa. El email se muestra sin poder editarse, para que quien llegó vea
| de qué cuenta se trata.
*/

type Props = {
    nombre: string;
    email: string;
    url: string;
    passwordRules: string;
};

export default function ElegirContrasena({
    nombre,
    email,
    url,
    passwordRules,
}: Props) {
    return (
        <>
            <Head title="Elegir mi contraseña" />

            <Form
                action={url}
                method="post"
                resetOnSuccess={['password', 'password_confirmation']}
            >
                {({ processing, errors }) => (
                    <div className="grid gap-6">
                        <p className="text-muted-foreground text-sm">
                            Hola, {nombre}. Elegí la contraseña con la que vas a
                            entrar.
                        </p>

                        <div className="grid gap-2">
                            <Label htmlFor="email">Email</Label>
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                autoComplete="username"
                                value={email}
                                className="mt-1 block w-full"
                                readOnly
                            />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password">Contraseña</Label>
                            <PasswordInput
                                id="password"
                                name="password"
                                autoComplete="new-password"
                                className="mt-1 block w-full"
                                autoFocus
                                placeholder="Al menos 8 caracteres"
                                passwordrules={passwordRules}
                            />
                            <InputError message={errors.password} />
                        </div>

                        <div className="grid gap-2">
                            <Label htmlFor="password_confirmation">
                                Repetir la contraseña
                            </Label>
                            <PasswordInput
                                id="password_confirmation"
                                name="password_confirmation"
                                autoComplete="new-password"
                                className="mt-1 block w-full"
                                placeholder="La misma otra vez"
                                passwordrules={passwordRules}
                            />
                            <InputError
                                message={errors.password_confirmation}
                                className="mt-2"
                            />
                        </div>

                        <Button
                            type="submit"
                            className="mt-4 w-full"
                            disabled={processing}
                            data-test="elegir-contrasena-button"
                        >
                            {processing && <Spinner />}
                            Guardar mi contraseña
                        </Button>
                    </div>
                )}
            </Form>
        </>
    );
}

ElegirContrasena.layout = {
    title: 'Elegir mi contraseña',
    description: 'Es el último paso para poder entrar',
};
