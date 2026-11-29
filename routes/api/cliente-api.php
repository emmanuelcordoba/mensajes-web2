<?php

use App\Http\Controllers\Api\ClienteApi\V1\PedidoController;
use App\Services\CredencialDeIntegracion;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| La integración de terceros
|--------------------------------------------------------------------------
|
| Un consumidor externo cotiza un viaje y da de alta un pedido. Son dos rutas.
|
| ⚠️ **No tiene tráfico desde el 2021-12-02**: 76 pedidos en total, ninguno en casi cuatro
| años, y una sola cuenta con el rol `cliente_api`. Es DEP-3. Se porta porque mientras la
| cuenta exista el endpoint tiene que estar, y darla de baja es una decisión de la empresa.
|
| ⚠️ **Las URL no llevan versión**, como las del cadete. La versión vive en la carpeta del
| controlador, que es donde dice qué contrato implementa cada clase. El día que haga falta una
| v2, las URL van a tener que empezar a decirlo.
|
| ⚠️ **El prefijo cambió: el sistema viejo las sirve en `/api/usersapi/`.** Se renombró a
| `clientesapi` el 2026-11-27, antes de que hubiera un consumidor: quien da de alta por acá es
| un cliente que tiene una cuenta —el rol se llama `cliente_api`—, y «users» no decía nada de
| eso. Se pudo romper la compatibilidad porque **no hay nadie usándola**: sin tráfico desde el
| 2021-12-02 y sin ninguna credencial emitida todavía (ver API 1/7). Si alguna vez apareciera
| un consumidor viejo, lo que corresponde es un alias de `usersapi` y no deshacer esto.
|
| ⚠️ **Y queda a un carácter de `clientesapp`**, que es la app de los clientes, igual que
| `Api\ClienteApi` de `Api\ClienteApp`. Se asumió a sabiendas: el nombre tiene que decir quién
| consume, y el rol de la ruta ya se llama `cliente_api`. Al leer un `use` o un nombre de ruta
| conviene mirar la última letra.
|
| ⚠️ **El rol no alcanza, y por eso cada ruta pide su permiso.** `rol:cliente_api` dice
| quién entra al grupo; `permisos:` dice qué puede hacer ESTE token. Es lo que deja darle
| a un tercero una credencial que cotiza y no da de alta. Ver `CredencialDeIntegracion`.
|
| ⚠️ **El precio nunca se recibe.** Las dos rutas lo calculan en el servidor. Ver
| `PedidoController` y `CotizacionDeViaje`.
|
| ⚠️ **Y un tercer filtro, `ip`, que mira de DÓNDE llega.** Si la cuenta tiene cargada una
| lista de IP, su credencial sólo se acepta desde ahí; sin lista —que es como nacen todas—
| pasa igual que antes. Va último de los tres a propósito: la lista es de la cuenta, así que
| antes de `auth:sanctum` no habría nada que mirar. Ver `VerificarIpDeLaApi`, y
| `IpDeQuienLlama` para el detalle incómodo de que `$request->ip()` no sirve detrás de
| Cloudflare.
*/

Route::prefix('clientesapi')->middleware(['auth:sanctum', 'rol:cliente_api', 'ip'])->group(function (): void {
    Route::post('pedidos/cotizar', [PedidoController::class, 'cotizar'])
        ->middleware('permisos:'.CredencialDeIntegracion::COTIZAR)
        ->name('api.cliente-api.v1.pedidos.cotizar');
    Route::post('pedidos', [PedidoController::class, 'store'])
        ->middleware('permisos:'.CredencialDeIntegracion::CREAR)
        ->name('api.cliente-api.v1.pedidos.store');

    /*
    | La lectura: el tercero pregunta por su pedido.
    |
    | ⚠️ **Hay dos maneras de nombrarlo y van en rutas separadas a propósito.** Por nuestro id
    | y por la referencia que él le puso. Que la referencia tenga su propio segmento
    | —`pedidos/referencia/{referencia}`— en lugar de compartir `pedidos/{pedido}` es porque
    | **una referencia puede ser un número**: un tercero que numera sus pedidos de a uno manda
    | `1`, y entonces `pedidos/1` sería ambiguo entre su primer pedido y el pedido 1 de la
    | base, que es de otro. Con dos rutas no hay nada que adivinar. Ver API 3/7.
    |
    | ⚠️ **La ruta literal va ANTES de `pedidos/{pedido}`**, que si no se come la palabra
    | «referencia». El `whereNumber` lo cubriría igual, y están los dos: el orden es lo que
    | sostiene esto el día que el id deje de ser numérico. Es lo mismo que hace
    | `direcciones/recientes` en las rutas de la app.
    |
    | ⚠️ **Y las dos tienen su propio balde de tope**, que no descuenta del de los 120 del
    | alta: un tercero consulta mucho más de lo que carga, y ninguna cantidad de consultas
    | puede dejarlo sin poder dar de alta. Ver `AppServiceProvider::CONSULTAS_DE_LA_API`.
    */
    Route::get('pedidos/referencia/{referencia}', [PedidoController::class, 'porReferencia'])
        ->middleware('permisos:'.CredencialDeIntegracion::LEER)
        ->name('api.cliente-api.v1.pedidos.por-referencia');

    Route::get('pedidos/{pedido}', [PedidoController::class, 'show'])
        ->whereNumber('pedido')
        ->middleware('permisos:'.CredencialDeIntegracion::LEER)
        ->name('api.cliente-api.v1.pedidos.show');
});
