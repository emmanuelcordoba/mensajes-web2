<?php

use App\Http\Controllers\Api\ClienteApp\V1\AuthController;
use App\Http\Controllers\Api\ClienteApp\V1\ClienteController;
use App\Http\Controllers\Api\ClienteApp\V1\PedidoController;
use App\Http\Controllers\Api\ClienteApp\V1\VerificacionController;
use App\Http\Controllers\Api\ClienteApp\V2\ConfiguracionController;
use App\Http\Controllers\Api\ClienteApp\V2\DireccionController;
use App\Http\Controllers\Api\ClienteApp\V2\PedidoController as PedidoControllerV2;
use App\Http\Controllers\Api\ClienteApp\V2\SeguimientoController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| La app de clientes
|--------------------------------------------------------------------------
|
| ⚠️ **Acá viven las DOS versiones**, y por eso el archivo no lleva ninguna en el nombre: la
| app usa las dos a la vez —el listado y el perfil por la v1, el alta y la cotización por la
| v2—, así que partirlas en dos archivos obligaría a leer los dos para entender qué ve esta
| app. Es el mismo motivo por el que el consumidor va antes que la versión en las carpetas de
| los controladores, donde la versión sí importa porque es la forma de cada contrato.
|
| ⚠️ **Las URL las manda la app**, que está publicada en los teléfonos y pide
| `/api/clientesapp/login`, `/api/clientesapp/verificar/{user}` y compañía. El prefijo
| `clientesapp` se ve raro al lado de las rutas del cadete, que no llevan ninguno, y se queda.
|
| ⚠️ **Esta app declara UNA interfaz en todo `interfaces.ts`.** El contrato está implícito en
| lo que leen las pantallas, así que cada respuesta dice en su recurso de dónde salió cada
| campo. Es lo que vuelve delicado tocar cualquier cosa de acá.
|
| ⚠️ **Está completa.** De los 18 endpoints del sistema viejo se portaron 17: los dos que
| quedaron afuera son `v2/clientesapp/get-setup` y el alta de pedidos de la v1, y los dos
| están muertos.
|
| ⚠️ **`get-setup` NO se porta.** Su único consumidor dejó de llamarlo el 2024-06-30 —commit
| `1333550` de la app— cuando el precio pasó a calcularlo el servidor. Ver `ClienteController`.
|
| ⚠️ **El alta de pedidos de la v1 tampoco**: se borró del sistema viejo el 2026-08-11 porque
| el último pedido creado por esa vía fue del 2025-01-30 mientras la v2 seguía activa. Ver
| DEP-2.
|
| ⚠️ **La v2 no reemplaza a la v1: la completa.** La app usa las dos a la vez —el listado por
| la v1, el alta por la v2—, así que las rutas de las dos viven en este archivo y no en uno
| aparte. Lo que la v2 tiene son dos endpoints que se agregaron después.
*/

Route::prefix('clientesapp')->group(function (): void {
    /*
    | Las públicas.
    |
    | ⚠️ `verificar/{user}` y su `reenviar` se identifican por el id de la cuenta en la URL, y
    | ese id acá es un entero correlativo. Lo que las sostiene está en
    | `VerificacionDeEmailDeCliente`.
    |
    | ⚠️ El ingreso y el registro con Facebook del sistema viejo no están: se borraron allá el
    | 2026-08-11 porque el handler de la app estaba vacío y había un solo usuario con
    | `facebook_id`, sin contraseña y sin ningún pedido en seis años. Ver DEP-1.
    */
    Route::post('login', [AuthController::class, 'login'])->name('api.cliente-app.v1.login');
    Route::post('register', [AuthController::class, 'registrarse'])->name('api.cliente-app.v1.registro');

    Route::get('registerCliente/getCliente', [AuthController::class, 'buscarPorNumero'])
        ->name('api.cliente-app.v1.registro.buscar');
    Route::post('registerCliente/{cliente}', [AuthController::class, 'registrarClienteDelPanel'])
        ->name('api.cliente-app.v1.registro.existente');

    Route::post('verificar/{user}', [VerificacionController::class, 'verificar'])
        ->name('api.cliente-app.v1.verificar');
    Route::get('verificar/{user}/reenviar', [VerificacionController::class, 'reenviar'])
        ->name('api.cliente-app.v1.verificar.reenviar');

    /*
    | Y lo que necesita un token.
    |
    | ⚠️ El rol se exige además del token: el mismo guard lo usan la app del cadete y la
    | integración. Ver SEC-13.
    */
    Route::middleware(['auth:sanctum', 'rol:cliente_app'])->group(function (): void {
        Route::post('logout', [AuthController::class, 'logout'])->name('api.cliente-app.v1.logout');

        Route::post('guardarfcmtoken', [ClienteController::class, 'guardarFcmToken'])
            ->name('api.cliente-app.v1.fcm-token');
        Route::get('getinicio', [ClienteController::class, 'inicio'])->name('api.cliente-app.v1.inicio');
        Route::get('getperfil', [ClienteController::class, 'perfil'])->name('api.cliente-app.v1.perfil');
        Route::post('editarperfil', [ClienteController::class, 'guardarPerfil'])
            ->name('api.cliente-app.v1.perfil.guardar');

        /*
        | Los pedidos.
        |
        | ⚠️ El binding resuelve cualquier pedido por id, sin mirar de quién es, así que los
        | tres los comprueban y contestan 404 —no 403— cuando no es del cliente: un 403
        | confirma que existe, y los ids son correlativos.
        */
        Route::get('getpedidos', [PedidoController::class, 'index'])->name('api.cliente-app.v1.pedidos.index');
        Route::get('pedidos/{pedido}', [PedidoController::class, 'show'])->name('api.cliente-app.v1.pedidos.show');
        Route::post('pedidos/{pedido}/aceptar', [PedidoController::class, 'aceptar'])
            ->name('api.cliente-app.v1.pedidos.aceptar');
        Route::delete('pedidos/{pedido}', [PedidoController::class, 'destroy'])
            ->name('api.cliente-app.v1.pedidos.destroy');
    });
});

/*
| Y la v2: el alta y la cotización, más las direcciones guardadas.
|
| ⚠️ `cotizar` va ANTES de nada que pueda comérselo y es un GET con parámetros, como la pide
| la app. El alta es un POST a `pedidos/` con la barra final: así la manda
| `data.service.ts:70`.
|
| ⚠️ **Las direcciones son lo primero de esta app cuyas URL NO las manda un teléfono
| publicado**, así que son las que uno elegiría: un recurso REST, con `principal` como su
| propia acción porque no es un campo que se edite sino una operación de dos escrituras. Ver
| `DireccionController`.
|
| ⚠️ `{direccion}` es un entero y no un binding: el controlador la busca entre las del cliente
| del token, que es lo que impide ver la de otro. Un binding resolvería cualquier id y dejaría
| la comprobación como un paso que hay que recordar en cada endpoint nuevo.
*/
Route::prefix('v2/clientesapp')->middleware(['auth:sanctum', 'rol:cliente_app'])->group(function (): void {
    /*
    | Lo que la app tiene escrito adentro y debería preguntar: hoy, el área de cobertura.
    |
    | ⚠️ Endpoint propio y no un campo más de `getinicio`, porque las publicidades cambian
    | seguido y esto casi nunca: la app tiene que poder guardarlo y andar sin red con la
    | última copia. Ver `ConfiguracionController`.
    */
    Route::get('configuracion', [ConfiguracionController::class, 'index'])
        ->name('api.cliente-app.v2.configuracion');

    Route::get('pedidos/cotizar', [PedidoControllerV2::class, 'cotizar'])
        ->name('api.cliente-app.v2.pedidos.cotizar');

    /*
    | Los que esperan que el cliente conteste: con esto la app avisa en la pantalla de inicio
    | y pone el punto en la pestaña.
    |
    | ⚠️ Endpoint propio, por lo mismo que `configuracion`: esto cambia cuando la central
    | cotiza y el carrusel de `getinicio` casi nunca. Y va en la V2 porque es nuevo: ningún
    | teléfono publicado lo pide.
    */
    Route::get('pedidos/a-responder', [PedidoControllerV2::class, 'aResponder'])
        ->name('api.cliente-app.v2.pedidos.a-responder');

    Route::post('pedidos', [PedidoControllerV2::class, 'store'])
        ->name('api.cliente-app.v2.pedidos.store');

    /*
    | Dónde está el cadete que lleva un pedido, mientras lo lleva.
    |
    | ⚠️ **Va DESPUÉS de `pedidos/cotizar` y `pedidos/a-responder`**, que son las dos URL
    | fijas que empiezan igual, y con `whereNumber` encima: sin eso, el día que se agregue
    | otra palabra ahí adelante, este comodín se la come.
    |
    | ⚠️ **Es un endpoint aparte del detalle y no un campo suyo**, porque el detalle se pide
    | una vez al abrir la pantalla y esto se repregunta cada pocos segundos mientras el
    | cliente la mira. Ver `SeguimientoController`.
    |
    | ⚠️ **Y va en la V2 aunque el detalle esté en la V1**: la carpeta dice qué contrato
    | implementa el código, y ningún teléfono publicado pide esto. La app vieja sigue
    | pidiendo el detalle a la V1 sin enterarse.
    */
    Route::get('pedidos/{pedido}/seguimiento', SeguimientoController::class)
        ->whereNumber('pedido')
        ->name('api.cliente-app.v2.pedidos.seguimiento');

    Route::get('direcciones', [DireccionController::class, 'index'])
        ->name('api.cliente-app.v2.direcciones.index');

    // ⚠️ Antes de cualquier `direcciones/{direccion}`: aunque hoy el parámetro sea numérico y
    // no pueda comerse esta URL, el orden es lo que lo sostiene si mañana deja de serlo.
    Route::get('direcciones/recientes', [DireccionController::class, 'recientes'])
        ->name('api.cliente-app.v2.direcciones.recientes');

    Route::post('direcciones', [DireccionController::class, 'store'])
        ->name('api.cliente-app.v2.direcciones.store');
    Route::patch('direcciones/{direccion}', [DireccionController::class, 'update'])
        ->whereNumber('direccion')
        ->name('api.cliente-app.v2.direcciones.update');
    Route::post('direcciones/{direccion}/principal', [DireccionController::class, 'principal'])
        ->whereNumber('direccion')
        ->name('api.cliente-app.v2.direcciones.principal');
    Route::delete('direcciones/{direccion}', [DireccionController::class, 'destroy'])
        ->whereNumber('direccion')
        ->name('api.cliente-app.v2.direcciones.destroy');
});
