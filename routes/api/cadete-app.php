<?php

use App\Http\Controllers\Api\CadeteApp\V1\CadeteController;
use App\Http\Controllers\Api\CadeteApp\V1\CobranzaController;
use App\Http\Controllers\Api\CadeteApp\V1\ErrorLogController;
use App\Http\Controllers\Api\CadeteApp\V1\MensajeController;
use App\Http\Controllers\Api\CadeteApp\V1\PedidoController;
use App\Http\Controllers\Api\CadeteApp\V1\PostulacionController;
use App\Http\Controllers\Api\CadeteApp\V1\RecuperarContrasenaController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| La app del cadete
|--------------------------------------------------------------------------
|
| ⚠️ **Hoy habla una sola versión, y el nombre del archivo no la dice** —igual que el de la
| app de clientes, que habla dos—: un archivo por consumidor, y la versión en las carpetas de
| los controladores, que es donde dice qué contrato implementa cada clase. El día que haga
| falta un V2 del cadete, sus rutas entran acá al lado de las de hoy, como las de clientes.
|
| ⚠️ **Las URL las manda la app, no este archivo.** Está publicada en los teléfonos y pide
| `/api/getcadete`, `/api/cambiarestado` y `/api/pedidos/aceptar?id=`, sin prefijo de versión
| y con esos nombres. No se pueden acomodar sin republicar la app y esperar a que todos la
| actualicen, y mientras tanto el que no actualizó no puede trabajar. Lo que lee está
| declarado en `mensajes-cadeteria-cadete-app/src/app/interfaces/interfaces.ts`.
|
| ⚠️ **Está completa**: con qué un cadete entra a la cola, qué hace con sus pedidos, su
| perfil con el historial, el chat con la central, la cobranza, el token de las
| notificaciones, la postulación y el reseteo de contraseña. De los 22 endpoints del sistema
| viejo se portaron 20: `getAsignados` y `getAceptados` quedaron afuera, y por qué está más
| abajo.
|
| ⚠️ `getAsignados` y `getAceptados` del sistema viejo **no se portan**: buscados en toda la
| historia del repositorio de la app, nunca se llamaron.
*/

/*
| ⚠️ Los nombres llevan el consumidor y la versión —`api.cadete-app.v1.pedidos.index`— y no
| es verborragia: la app de clientes también lista pedidos, y `api.pedidos.index` no puede
| ser de los dos. El sistema viejo lo resuelve a medias —`cadetes.login` tiene dueño,
| `pedidos.aceptar` no— y por eso las rutas de clientes directamente no tienen nombre.
*/

/*
| Las públicas: por donde se entra, por donde se pide trabajo, por donde se recupera la
| contraseña y por donde las apps avisan que algo se les rompió.
|
| ⚠️ **Las dos de la contraseña las comparten las dos apps**, y en el sistema viejo viven en
| `Api/Auth/`, afuera de los cuatro consumidores, justamente porque no son de uno solo. Acá
| quedan con una nota en el controlador en vez de duplicarse; el día que una de las dos apps
| necesite otra cosa, se separan.
|
| ⚠️ **El límite de pedidos está en el grupo `api`**, no acá: son 120 por minuto, los mismos
| que el sistema viejo pone en su Kernel. Ver `bootstrap/app.php`.
*/
Route::post('cadetes/login', [CadeteController::class, 'login'])->name('api.cadete-app.v1.login');
Route::post('postulacion', [PostulacionController::class, 'store'])->name('api.cadete-app.v1.postulacion');

Route::post('password/sendcode', [RecuperarContrasenaController::class, 'enviarCodigo'])
    ->name('api.cadete-app.v1.password.codigo');
Route::post('password/reset', [RecuperarContrasenaController::class, 'restablecer'])
    ->name('api.cadete-app.v1.password.reset');

/*
| Y la cuarta: lo que las apps reportan cuando algo se les rompió en el teléfono.
|
| ⚠️ **También la comparten las dos apps**, por lo mismo que las dos de la contraseña: en el
| sistema viejo vive en `Api\ErrorLogController`, afuera de los cuatro consumidores. Las dos
| la piden como `/api/errors` —`error-report.service.ts` en cada repositorio— y así se queda.
|
| ⚠️ **El nombre no lleva consumidor**, al revés que todas las demás, y es a propósito: no es
| de la app del cadete, es de las dos. Las de la contraseña se llaman `api.cadete-app.v1.…`
| porque ya se llamaban así; ésta nace sin dueño y conviene que se note.
|
| ⚠️ **Es pública a propósito**: buena parte de lo que interesa pasa sin sesión —el login que
| falla, el token vencido, el arranque que no levanta—. El controlador se queda con la cuenta
| cuando el token viene y todavía vale.
|
| ⚠️ **Tiene su propio balde de pedidos**, para que una app en un bucle de errores no se coma
| los 120 por minuto que ese mismo teléfono necesita para trabajar. Ver `AppServiceProvider`.
*/
Route::post('errors', [ErrorLogController::class, 'store'])->name('api.errors.store');

/*
| Y lo que necesita un token.
|
| ⚠️ El rol se exige además del token, y no es redundante: el mismo guard lo usan las apps
| de clientes, que se registran solas. Sin esto, el token de un cliente entraba a los
| endpoints del cadete. Ver SEC-13.
*/

/*
| ⚠️ Y `version:cadete` mira QUÉ VERSIÓN está hablando: por debajo del piso de
| `config/api.php` contesta 426. **Viene apagado**, así que hoy no cambia nada; el día que se
| suba, todo este grupo queda afuera de una vez.
|
| ⚠️ **Va en el grupo entero y no en algunas rutas, a propósito.** Dejar `pedidos/finalizar`
| abierto y bloquear `getcadete` da una app rota con pasos de más: sin refrescar la pantalla
| principal el cadete no ve siquiera el botón de finalizar. Si la versión hay que sacarla de
| la calle, se saca, y el pedido que estaba encima se reasigna desde el panel.
|
| ⚠️ El login, la postulación, la contraseña y `errors` quedan afuera porque están más
| arriba, y eso también es a propósito: a quien no puede entrar no hay dónde mostrarle el
| mensaje, y `errors` es por donde uno se entera de lo que pasó. Ver
| `VerificarVersionDeLaApp`.
*/
Route::middleware(['auth:sanctum', 'rol:cadete', 'version:cadete'])->group(function () {
    Route::get('getcadete', [CadeteController::class, 'getCadete'])->name('api.cadete-app.v1.cadete');
    Route::get('cambiarestado', [CadeteController::class, 'cambiarEstado'])->name('api.cadete-app.v1.estado');
    Route::post('actualizarubicacion', [CadeteController::class, 'actualizarUbicacion'])->name('api.cadete-app.v1.ubicacion');

    /*
    | El perfil y el historial.
    |
    | ⚠️ `getperfil` y `getcadete` se parecen y no son lo mismo: el primero devuelve la
    | CUENTA con el cadete adentro —es la pantalla de datos personales— y el segundo el
    | cadete con su lugar en la cola, que es lo que la pantalla principal refresca.
    */
    Route::get('getperfil', [CadeteController::class, 'getPerfil'])->name('api.cadete-app.v1.perfil');
    Route::post('editarperfil', [CadeteController::class, 'editarPerfil'])->name('api.cadete-app.v1.perfil.guardar');
    Route::get('historial', [CadeteController::class, 'historial'])->name('api.cadete-app.v1.historial');

    /*
    | El chat con la central.
    |
    | ⚠️ `mensajes/noleidos` va ANTES de nada que pueda comérselo, y `mensajes/store` es un
    | POST a una URL que dice qué hace: así las pide la app publicada.
    */
    Route::get('mensajes', [MensajeController::class, 'index'])->name('api.cadete-app.v1.mensajes.index');
    Route::get('mensajes/noleidos', [MensajeController::class, 'noLeidos'])->name('api.cadete-app.v1.mensajes.noleidos');
    Route::post('mensajes/store', [MensajeController::class, 'store'])->name('api.cadete-app.v1.mensajes.store');

    /*
    | La cobranza.
    |
    | ⚠️ Sólo tiene algo que mostrar para los 48 cadetes que cobran por saldo. Los otros 172
    | cobran una cuota semanal, que se arregla en la oficina.
    */
    Route::get('cobranza', [CobranzaController::class, 'index'])->name('api.cadete-app.v1.cobranza');
    Route::get('cobranza/saldo/movimientos', [CobranzaController::class, 'movimientos'])
        ->name('api.cadete-app.v1.cobranza.movimientos');

    /*
    | El teléfono y la salida.
    |
    | ⚠️ `guardarfcmtoken` es lo que hace que las notificaciones lleguen: sin ese token
    | guardado, al cadete no le avisa nada. La app lo manda sola al arrancar y cada vez que
    | Firebase se lo renueva.
    */
    Route::post('guardarfcmtoken', [CadeteController::class, 'guardarFcmToken'])
        ->name('api.cadete-app.v1.fcm-token');
    Route::post('cerrarsesion', [CadeteController::class, 'cerrarSesion'])
        ->name('api.cadete-app.v1.cerrar-sesion');

    /*
    | Los pedidos.
    |
    | ⚠️ Los tres botones son GET con `?id=`, que para algo que escribe está mal. Así los
    | llama la app publicada y cambiarlo le rompe la pantalla a quien no actualizó.
    |
    | ⚠️ Y van ANTES de `pedidos/{pedido}`, o el comodín se los come con el id «aceptar».
    */
    Route::get('pedidos', [PedidoController::class, 'index'])->name('api.cadete-app.v1.pedidos.index');
    Route::get('pedidos/aceptar', [PedidoController::class, 'aceptar'])->name('api.cadete-app.v1.pedidos.aceptar');
    Route::get('pedidos/rechazar', [PedidoController::class, 'rechazar'])->name('api.cadete-app.v1.pedidos.rechazar');
    Route::get('pedidos/finalizar', [PedidoController::class, 'finalizar'])->name('api.cadete-app.v1.pedidos.finalizar');
    Route::get('pedidos/{pedido}', [PedidoController::class, 'show'])->name('api.cadete-app.v1.pedidos.show');
});
