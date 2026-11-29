<?php

namespace App\Http\Controllers\Api\ClienteApp\V1;

use App\Http\Requests\Api\ClienteApp\V1\ListarPedidosRequest;
use App\Http\Resources\Api\ClienteApp\V1\PedidoDelCliente;
use App\Models\Pedido;
use App\Services\PedidoDelClienteApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Los pedidos de un cliente: mirarlos, aceptar la cotización y cancelar.
 *
 * El alta y la cotización están en la V2, que es donde la app las pide.
 *
 * ⚠️ **El binding de la ruta resuelve CUALQUIER pedido por id, sin mirar de quién es**, así
 * que los tres endpoints lo comprueban antes de leer o escribir. Y contestan **404 y no
 * 403**: un 403 confirma que el pedido existe, y los ids son correlativos.
 */
class PedidoController extends ControladorDeLaApp
{
    /**
     * Los pedidos del cliente, el más nuevo primero.
     *
     * ⚠️ **Antes devolvía TODOS, siempre.** Medido el 2026-11-26: el cliente con más pedidos
     * tiene 19.387 y su respuesta pesaba 5.121 KB, que viajaban en cada apertura de la
     * pestaña y en cada pull-to-refresh. De esos 19.387, los que esperaban algo de él eran 2.
     *
     * ⚠️ **Sin parámetros contesta lo mismo que antes**, hasta el tope de seguridad. Es lo que
     * deja que la app publicada siga andando: ella no manda nada. Con `limite` y `antes_de`
     * devuelve una página.
     *
     * ⚠️ **`hay_mas` y `proximo` son claves NUEVAS en una respuesta que la app publicada ya
     * lee.** Entran porque son aditivas: esa app toma `res['pedidos']` y no mira el resto.
     * Sacar o cambiar `pedidos` sí la rompería.
     */
    public function index(ListarPedidosRequest $request, PedidoDelClienteApp $pedidos): JsonResponse
    {
        $cliente = self::elCliente($request);

        $limite = $request->integer('limite') ?: null;

        $suyos = $pedidos->suyos(
            $cliente,
            $limite,
            $request->integer('antes_de') ?: null,
        );

        return response()->json([
            'ok' => true,
            'pedidos' => PedidoDelCliente::collection($suyos),

            // Si vale la pena pedir otra página. Se deduce de que la página haya venido
            // llena: pedir una más para saberlo costaría una consulta por pantalla, y lo peor
            // que pasa acá es un «Ver más» que no trae nada una vez.
            'hay_mas' => $limite !== null && $suyos->count() === min($limite, PedidoDelClienteApp::MAXIMO_POR_PAGINA),

            // El cursor para la próxima: el id del último que se llevó.
            'proximo' => $suyos->last()?->id,
        ]);
    }

    /** Uno. */
    public function show(Request $request, Pedido $pedido): JsonResponse
    {
        $cliente = self::elCliente($request);

        if (! PedidoDelClienteApp::esDe($pedido, $cliente)) {
            return self::error('No se encontró el pedido solicitado.', 404);
        }

        return response()->json([
            'ok' => true,
            // `conRepetir()` sólo acá: ésta es la pantalla que tiene el botón «pedir otro
            // igual», y el listado no lo dibuja. Ver `PedidoDelCliente`.
            'pedido' => (new PedidoDelCliente($pedido->load('cadete.user.foto', 'paradas')))->conRepetir(),
        ]);
    }

    /**
     * El cliente acepta la cotización.
     *
     * ⚠️ **Sólo desde Cotizado, o desde Aceptado, que es el mismo paso repetido.** Antes
     * cualquier estado pasaba a «Aceptado», así que un pedido En curso o Finalizado volvía
     * atrás. Ver API-3.
     */
    public function aceptar(Request $request, Pedido $pedido, PedidoDelClienteApp $pedidos): JsonResponse
    {
        $cliente = self::elCliente($request);

        if (! PedidoDelClienteApp::esDe($pedido, $cliente)) {
            return self::error('No se encontró el pedido solicitado.', 404);
        }

        if (! $pedidos->aceptar($pedido, self::laCuenta($request))) {
            return self::error('El pedido ya no se puede aceptar.', 422);
        }

        return response()->json(['ok' => true]);
    }

    /**
     * El cliente cancela el pedido.
     *
     * ⚠️ **Sólo mientras no tenga cadete.** Antes se borraba en cualquier estado, En curso y
     * Finalizado incluidos: o sea con el cadete en la calle. Ver API-3.
     *
     * La app llama a esto desde dos botones —«rechazar» y «cancelar»— y muestra su propio
     * texto en cada uno; para el servidor es la misma cosa.
     */
    public function destroy(Request $request, Pedido $pedido, PedidoDelClienteApp $pedidos): JsonResponse
    {
        $cliente = self::elCliente($request);

        if (! PedidoDelClienteApp::esDe($pedido, $cliente)) {
            return self::error('No se encontró el pedido solicitado.', 404);
        }

        if (! $pedidos->cancelar($pedido)) {
            return self::error('El pedido ya no se puede cancelar.', 422);
        }

        return response()->json(['ok' => true]);
    }
}
