<?php

namespace App\Http\Controllers\Api\ClienteApp\V2;

use App\Exceptions\DireccionRechazada;
use App\Exceptions\MapaNoDisponible;
use App\Http\Controllers\Api\ClienteApp\V1\ControladorDeLaApp;
use App\Http\Requests\Api\ClienteApp\V2\EditarDireccionRequest;
use App\Http\Requests\Api\ClienteApp\V2\GuardarDireccionRequest;
use App\Http\Resources\Api\ClienteApp\V2\DireccionDelCliente;
use App\Http\Resources\Api\ClienteApp\V2\DireccionReciente;
use App\Models\Cliente;
use App\Models\DireccionCliente;
use App\Services\DireccionesDelCliente;
use App\Services\DireccionesRecientes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Las direcciones que el cliente se guarda para no volver a tipearlas.
 *
 * Es la puerta de la tabla de 1/8. Lo que decide —la cobertura, el tope, la única principal,
 * la sincronía con `clientes.direccion`— está en `DireccionesDelCliente`; acá sólo se traduce
 * a respuestas.
 *
 * ⚠️ **La dirección se busca SIEMPRE dentro de las del cliente del token**, con
 * `$cliente->direcciones()->find($id)`, y no con el binding de la ruta más una comprobación
 * como hacen los pedidos. Son dos formas de llegar al mismo lugar y ésta tiene una ventaja:
 * no se puede olvidar. El binding resuelve cualquier id y deja la comprobación como un paso
 * suelto que hay que recordar en cada método nuevo —los pedidos lo repiten tres veces—, y acá
 * son cuatro endpoints. El antecedente de SEC-15 es sobre esto mismo.
 *
 * Y contesta **404 y no 403** cuando la dirección no es suya, por el motivo del resto de la
 * app: un 403 confirma que existe, y los ids son correlativos.
 *
 * ⚠️ **Google puede estar caído y eso es 503**, no un error del cliente: guardar necesita
 * resolver el `place_id` y no hay a qué caer, igual que `cotizar` en la API de integración.
 * Inventar la localidad para poder guardar sería meter en la tabla justo lo que la tabla
 * impide.
 */
class DireccionController extends ControladorDeLaApp
{
    public function __construct(protected DireccionesDelCliente $direcciones) {}

    /**
     * Las que tiene guardadas.
     *
     * ⚠️ `maximo` viaja en la respuesta para que la app no tenga el número escrito adentro:
     * si el tope cambia, la pantalla se entera sola. Es el mismo problema que hoy tiene la
     * lista de localidades, copiada a mano en `alta.page.ts` y que ya no se puede arreglar
     * sin publicar la app. Ver 5/8.
     */
    public function index(Request $request): JsonResponse
    {
        $cliente = self::elCliente($request);

        return response()->json([
            'ok' => true,
            'direcciones' => DireccionDelCliente::collection($this->direcciones->suyas($cliente)),
            'maximo' => DireccionCliente::MAXIMO_POR_CLIENTE,
        ]);
    }

    /**
     * Las que usó últimamente y todavía no guardó.
     *
     * No son filas que el cliente administre: salen de las paradas de sus propios pedidos, que
     * es lo que 3/8 empezó a guardar. Lo que decide cuáles y en qué orden está en
     * `DireccionesRecientes`.
     *
     * ⚠️ **Va en el mismo recurso que las guardadas y no en `pedidos`**, aunque salga de los
     * pedidos: lo que la pantalla del alta pide es «las direcciones que puedo elegir», y que
     * unas vengan de una tabla y otras de un `DISTINCT ON` es cosa del servidor. El día que
     * esto tenga que salir de otro lado, la app no se entera.
     */
    public function recientes(Request $request, DireccionesRecientes $recientes): JsonResponse
    {
        $cliente = self::elCliente($request);

        return response()->json([
            'ok' => true,
            'recientes' => DireccionReciente::collection($recientes->suyas($cliente)),
        ]);
    }

    /** Guardar una nueva. */
    public function store(GuardarDireccionRequest $request): JsonResponse
    {
        $cliente = self::elCliente($request);

        try {
            $direccion = $this->direcciones->guardar($cliente, $request->validated());
        } catch (DireccionRechazada $e) {
            // El mensaje es para mostrar: dice si fue la cobertura, el tope o que ya la tenía.
            return self::error($e->getMessage(), 422);
        } catch (MapaNoDisponible $e) {
            Log::warning('No se pudo guardar una dirección porque el mapa no respondió', [
                'cliente_id' => $cliente->id,
                'motivo' => $e->getMessage(),
            ]);

            return self::error('No pudimos verificar la dirección en este momento. Probá de nuevo en un rato.', 503);
        }

        return response()->json([
            'ok' => true,
            'direccion' => new DireccionDelCliente($direccion),
        ], 201);
    }

    /** Cambiar el nombre o el depto. */
    public function update(EditarDireccionRequest $request, int $direccion): JsonResponse
    {
        $cliente = self::elCliente($request);
        $laSuya = self::suya($cliente, $direccion);

        try {
            $laSuya = $this->direcciones->editar($cliente, $laSuya, $request->validated());
        } catch (DireccionRechazada $e) {
            return self::error($e->getMessage(), 422);
        }

        return response()->json([
            'ok' => true,
            'direccion' => new DireccionDelCliente($laSuya),
        ]);
    }

    /**
     * Ponerla como la principal.
     *
     * Es la que la app ofrece primero y **la que ve la central en el panel**, así que la
     * pantalla tiene que decirlo antes de que el cliente la cambie. Ver 8/8.
     */
    public function principal(Request $request, int $direccion): JsonResponse
    {
        $cliente = self::elCliente($request);
        $laSuya = self::suya($cliente, $direccion);

        return response()->json([
            'ok' => true,
            'direccion' => new DireccionDelCliente($this->direcciones->marcarPrincipal($cliente, $laSuya)),
        ]);
    }

    /** Borrarla. */
    public function destroy(Request $request, int $direccion): JsonResponse
    {
        $cliente = self::elCliente($request);

        $this->direcciones->borrar($cliente, self::suya($cliente, $direccion));

        return response()->json(['ok' => true]);
    }

    /**
     * La dirección del cliente con este id, o se corta con 404.
     *
     * Una ya borrada no está: la relación excluye los borrados lógicos, así que un segundo
     * `DELETE` del mismo id contesta 404 y no vuelve a tocar nada.
     */
    protected static function suya(Cliente $cliente, int $id): DireccionCliente
    {
        $direccion = $cliente->direcciones()->find($id);

        if (! $direccion instanceof DireccionCliente) {
            self::frenar('No se encontró la dirección solicitada.', 404);
        }

        return $direccion;
    }
}
