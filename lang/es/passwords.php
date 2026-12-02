<?php

/*
| Lo que contesta el gestor de contraseñas de Laravel: las cinco respuestas del circuito
| de «olvidé mi contraseña».
|
| Sin este archivo salen en inglés —«We have emailed your password reset link.»— en la
| misma pantalla donde todo lo demás está en castellano. Es el mismo motivo por el que
| existe `lang/es/auth.php`: Laravel no trae los idiomas adentro.
|
| ⚠️ **`user` dice exactamente lo mismo que `sent`, y es a propósito.** Fortify devuelve
| tal cual la respuesta del gestor: con el texto de Laravel, la pantalla de «olvidé mi
| contraseña» contesta «We can't find a user with that email address.» cuando el email no
| existe y otra cosa cuando sí, así que el formulario público termina diciendo qué cuentas
| hay. Comprobado el 2026-12-02: esta versión de Fortify no trae ninguna protección contra
| eso, así que la cubre esta línea. Es la misma decisión que `auth.failed`.
*/

return [
    'reset' => 'Tu contraseña quedó cambiada.',
    'sent' => 'Si ese email tiene una cuenta, le mandamos el enlace para cambiar la contraseña.',
    'throttled' => 'Esperá un momento antes de volver a pedirlo.',
    'token' => 'Ese enlace ya no sirve. Pedí uno nuevo.',
    'user' => 'Si ese email tiene una cuenta, le mandamos el enlace para cambiar la contraseña.',
];
