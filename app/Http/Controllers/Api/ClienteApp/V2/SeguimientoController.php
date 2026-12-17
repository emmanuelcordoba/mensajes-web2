<?php

namespace App\Http\Controllers\Api\ClienteApp\V2;

use App\Http\Controllers\Api\ClienteApp\V1\ControladorDeLaApp;
use App\Models\Pedido;
use App\Services\PedidoDelClienteApp;
use App\Support\SeguimientoDelPedido;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Dónde está el cadete que lleva un pedido.
 *
 * Es lo que la pantalla del pedido repregunta mientras el cliente la mira. Qué se puede ver
 * y qué no lo decide `SeguimientoDelPedido`; acá sólo está quién puede preguntar.
 *
 * ## Por qué es su propio endpoint y no un campo más del detalle
 *
 * El detalle se pide una vez al abrir la pantalla y esto se repregunta cada pocos segundos.
 * Metido ahí adentro, cada repregunta traería de nuevo las direcciones, el precio, el
 * prellenado para repetir y la foto firmada del cadete, que no cambian durante el viaje. Y al
 * revés: la app tendría que repedir el detalle entero para mover un pin.
 *
 * ⚠️ **Contesta 404 y no 403 para el pedido de otro**, como los tres endpoints del detalle:
 * un 403 confirma que el pedido existe, y los ids son correlativos.
 *
 * ⚠️ **No contesta 404 ni 422 cuando no hay nada que mostrar.** Un pedido que terminó, uno
 * cuyo cadete no manda posiciones y uno que se pasó de la ventana son respuestas normales con
 * `cadete: null` y un `motivo`: la pantalla tiene que poder decir por qué el mapa no está, y
 * un error la dejaría sin con qué distinguir eso de la red caída.
 */
class SeguimientoController extends ControladorDeLaApp
{
    public function __invoke(Request $request, Pedido $pedido): JsonResponse
    {
        $cliente = self::elCliente($request);

        if (! PedidoDelClienteApp::esDe($pedido, $cliente)) {
            return self::error('No se encontró el pedido solicitado.', 404);
        }

        return response()->json([
            'ok' => true,
            // `cadete` sin su cuenta ni su foto: lo único que se lee de él son las coordenadas
            // y la fecha. `paradas` es para el otro extremo del mapa.
            'seguimiento' => SeguimientoDelPedido::de($pedido->load(['cadete', 'paradas'])),
        ]);
    }
}
