<?php

namespace App\Http\Controllers\Api\ClienteApp\V2;

use App\Http\Controllers\Api\ClienteApp\V1\ControladorDeLaApp;
use App\Http\Requests\Api\ClienteApp\V2\CotizarPedidoRequest;
use App\Http\Requests\Api\ClienteApp\V2\CrearPedidoRequest;
use App\Http\Resources\Api\ClienteApp\V1\PedidoDelCliente;
use App\Models\Configuracion;
use App\Models\Pedido;
use App\Services\Cotizador;
use App\Services\PedidoDelClienteApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Cargar un pedido y cotizarlo. Es lo único que vive en la V2.
 *
 * ⚠️ **La V2 no reemplaza a la V1: la completa.** La app usa las dos a la vez —pide el
 * listado y el detalle por la V1 y carga el pedido por la V2— porque la V2 son dos endpoints
 * que se agregaron después, cuando el alta pasó a cotizar contra el servidor. No es una
 * versión nueva del contrato, y por eso extiende la misma base y usa el mismo recurso: el
 * formato de error es del consumidor, no de la versión.
 *
 * ⚠️ El alta de pedidos de la V1 **no existe**: se borró del sistema viejo el 2026-08-11
 * porque el último pedido creado por esa vía fue del 2025-01-30 mientras la V2 seguía activa.
 * Ver DEP-2.
 */
class PedidoController extends ControladorDeLaApp
{
    /**
     * Cuánto sale el envío.
     *
     * ⚠️ **Usa el mismo `Cotizador` que el mostrador**, y ahí está lo que se gana: en el
     * sistema viejo esto llama a `Pedido::cotizar()`, el mismo método que el panel, pero
     * nadie garantizaba que siguieran coincidiendo. Una tarifa, dos lectores. Las pruebas
     * cruzadas de la cotización —20 viajes reales contra el sistema viejo— están en
     * `CotizadorTest`.
     *
     * ⚠️ **La distancia llega en metros** y no en kilómetros; lo manda así la app.
     */
    public function cotizar(CotizarPedidoRequest $request, Cotizador $cotizador): JsonResponse
    {
        self::elCliente($request);

        $montoCrudo = $request->input('envia_dinero_monto');
        $garantia = is_numeric($montoCrudo) ? (string) $montoCrudo : null;

        $metros = $request->integer('distancia');
        $retorno = $request->boolean('retorno_origen');

        $costo = $cotizador->cotizar($metros, $retorno, $garantia);

        return response()->json([
            'ok' => true,
            // ⚠️ La app lo declara `costo: number` —es su ÚNICA interfaz, `RespCotizarPedido`—
            // y lo guarda para mandarlo de vuelta en el alta. Sale sin los ceros de atrás,
            // que es lo que escribía el float del sistema viejo.
            'costo' => Pedido::montoParaMostrar($costo),
            // Y esto es texto o null, también declarado. Es un cartel que la oficina edita.
            'tiempo_de_demora' => Configuracion::valor('TIEMPO_DE_DEMORA'),

            // ⚠️ De qué está hecho ese precio, para que la app pueda poner «suma $1.800» al
            // lado del interruptor del retorno en vez de dejar que lo elijan a ciegas. Las
            // tres partes suman exacto el `costo`; el porqué, y por qué esto no se calcula en
            // el teléfono, están en `Cotizador::desglose()`.
            'desglose' => array_map(
                Pedido::montoParaMostrar(...),
                $cotizador->desglose($metros, $retorno, $garantia),
            ),
        ]);
    }

    /**
     * El cliente carga el pedido.
     *
     * Nace **Aceptado**: el precio ya está acordado —lo cotizó el servidor dos pantallas
     * antes— así que no hay nada que confirmar. De ahí lo toma la central y lo asigna.
     *
     * Qué se acepta está en `CrearPedidoRequest`; cómo se escribe —y por qué el precio que
     * manda el cliente se cree—, en `PedidoDelClienteApp::crear()`.
     */
    public function store(CrearPedidoRequest $request, PedidoDelClienteApp $pedidos): JsonResponse
    {
        $cliente = self::elCliente($request);

        $pedido = $pedidos->crear($request->validated(), $cliente, self::laCuenta($request));

        return response()->json([
            'ok' => true,
            'pedido' => new PedidoDelCliente($pedido),
        ]);
    }

    /**
     * Los pedidos que están esperando que el cliente conteste.
     *
     * Con esto la app avisa en la pantalla de inicio y pone el punto en la pestaña de
     * Pedidos. Antes el cliente se enteraba de que le habían cotizado sólo si entraba a la
     * pestaña y refrescaba: la notificación push llega, pero con la app abierta Android no la
     * dibuja y la app no hacía nada con ella.
     *
     * ⚠️ **Es un GET que la app pide seguido** —al abrir, al volver del fondo y cuando llega
     * una notificación—, así que devuelve lo mínimo y acotado: ver
     * `PedidoDelClienteApp::aResponder()`.
     *
     * ⚠️ **`cuantos` sale de contar lo que se devuelve**, que es lo que la pantalla dibuja. No
     * es un `COUNT` aparte: con el tope de 20 los dos números coinciden salvo en un cliente
     * que tuviera 21 cotizaciones sin contestar, y ahí «20» y «más de 20» dicen lo mismo.
     */
    public function aResponder(Request $request, PedidoDelClienteApp $pedidos): JsonResponse
    {
        $cliente = self::elCliente($request);

        $suyos = $pedidos->aResponder($cliente);

        return response()->json([
            'ok' => true,
            'cuantos' => $suyos->count(),
            'pedidos' => PedidoDelCliente::collection($suyos),
        ]);
    }
}
