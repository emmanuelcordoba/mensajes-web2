<?php

namespace App\Http\Controllers\Api\ClienteApi\V1;

use App\Exceptions\MapaNoDisponible;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\ClienteApi\V1\CotizarViajeRequest;
use App\Http\Requests\Api\ClienteApi\V1\CrearPedidoPorApiRequest;
use App\Http\Resources\Api\ClienteApi\V1\PedidoDeLaApi;
use App\Models\Configuracion;
use App\Models\LogEstadoPedido;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\User;
use App\Services\CotizacionDeViaje;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * La API de integración: un tercero cotiza un viaje y da de alta un pedido.
 *
 * ⚠️ **No tiene tráfico desde el 2021-12-02.** Son 76 pedidos en total —27 en 2020 y 49 en
 * 2021—, ninguno en casi cuatro años, y hay una sola cuenta con el rol `cliente_api`. Es
 * DEP-3. Se porta igual porque la decisión de darla de baja no es técnica: mientras exista la
 * cuenta, el endpoint tiene que estar.
 *
 * ⚠️ **Y por eso mismo no hay contrato publicado que preservar.** El vocabulario de esta API
 * se cambió entero en el sistema viejo el 2026-08-28 —`negocio`/`cliente` pasaron a
 * `origen`/`destino`—, rompiendo compatibilidad a sabiendas, justamente porque nadie la usa.
 * Acá se porta el diseño de hoy; lo que no se copia son los descuidos.
 *
 * ⚠️ **El precio NO se recibe nunca.** Las dos rutas lo calculan con el mismo
 * `CotizacionDeViaje`, así que el que se muestra al cotizar es el que queda al dar de alta. Es
 * la diferencia con el alta de la app de clientes, que acepta el `costo` del teléfono: ver
 * COT-1.
 *
 * ⚠️ **Los dos endpoints tratan la caída de Google distinto, y es a propósito.** Cotizar
 * contesta 503: lo único que hace es dar un precio, así que no hay a qué caer y conviene
 * reintentar. El alta crea el pedido igual, sin precio y en «Sin asignar», para que lo cotice
 * una persona desde el panel — que el proveedor de mapas esté caído no le hace perder el alta
 * al consumidor.
 */
class PedidoController extends Controller
{
    public function __construct(protected CotizacionDeViaje $cotizaciones) {}

    /**
     * Cotiza un viaje sin crear nada.
     *
     * Existe para que el consumidor pueda mostrar el precio antes de confirmar, igual que hace
     * la app de clientes. No escribe nada, así que se puede llamar las veces que haga falta.
     */
    public function cotizar(CotizarViajeRequest $request): JsonResponse
    {
        $datos = $request->validated();

        try {
            $cotizacion = $this->cotizaciones->para($datos);
        } catch (MapaNoDisponible $e) {
            Log::info('Cotización por API sin cotización automática', [
                'user_id' => $request->user()?->getAuthIdentifier(),
                'motivo' => $e->getMessage(),
            ]);

            return self::error('El servicio de cotización no está disponible en este momento.', 503);
        }

        if ($cotizacion['error'] !== null) {
            return self::error($cotizacion['error'], 422);
        }

        return response()->json([
            'ok' => true,
            'costo' => Pedido::montoParaMostrar($cotizacion['costo']),
            'distancia' => $cotizacion['distancia'],
            'tiempo_de_demora' => Configuracion::valor('TIEMPO_DE_DEMORA'),
        ]);
    }

    /**
     * Da de alta un pedido: cotiza y crea en una sola llamada.
     *
     * ⚠️ **Se cotiza ANTES de crear nada**: una dirección fuera de cobertura tiene que rebotar
     * sin dejar un pedido a medias en la base.
     */
    public function store(CrearPedidoPorApiRequest $request): JsonResponse
    {
        $datos = $request->validated();
        $cuenta = $request->user();

        if (! $cuenta instanceof User) {
            return self::error('No hay una cuenta autenticada.', 401);
        }

        $referencia = $datos['referencia_externa'] ?? null;

        /*
        | Si esta referencia ya tiene pedido, se devuelve ése y no se crea nada.
        |
        | ⚠️ **Va ANTES de llamar a Google**, y eso es la mitad del beneficio: un reintento que
        | llega cuando el original ya terminó no vuelve a pagar las tres llamadas. La otra
        | mitad —el reintento que llega mientras el original TODAVÍA está corriendo, que es el
        | caso que de verdad pasa cuando se vence un timeout— no la puede resolver ninguna
        | consulta previa, y la resuelve el índice único de más abajo.
        */
        if ($referencia !== null) {
            $yaCreado = self::elDeLaReferencia($cuenta, $referencia);

            if ($yaCreado !== null) {
                Log::info('Alta por API repetida: se devuelve el pedido original', [
                    'user_id' => $cuenta->id,
                    'pedido_id' => $yaCreado->id,
                    'numero' => $yaCreado->numero,
                ]);

                return self::elPedido($yaCreado, distancia: null);
            }
        }

        $sinCotizar = ['error' => null, 'costo' => null, 'distancia' => null, 'origen' => null, 'destino' => null];
        $mapasCaidos = false;

        try {
            $cotizacion = $this->cotizaciones->para($datos);
        } catch (MapaNoDisponible $e) {
            $mapasCaidos = true;
            $cotizacion = $sinCotizar;

            Log::warning('Alta por API sin cotización automática', [
                'user_id' => $cuenta->id,
                'motivo' => $e->getMessage(),
            ]);
        }

        if (! $mapasCaidos && $cotizacion['error'] !== null) {
            return self::error($cotizacion['error'], 422);
        }

        $crear = function () use ($datos, $cotizacion, $cuenta, $referencia): Pedido {
            $pedido = new Pedido;

            // ⚠️ Dos columnas con nombres heredados que no dicen lo que guardan:
            // `nombre_cliente` es de quién sale el envío y `responsable` quién lo recibe. La
            // API los llama `origen` y `destino`, que es lo que son.
            $pedido->nombre_cliente = $datos['origen'];
            $pedido->responsable = $datos['destino'];

            $pedido->direccion = CotizacionDeViaje::direccionParaGuardar($datos, 'origen', $cotizacion['origen']);
            $pedido->destino = CotizacionDeViaje::direccionParaGuardar($datos, 'destino', $cotizacion['destino']);

            $pedido->telefono = $datos['destino_telefono'] ?? null;
            $pedido->detalle = $datos['aclaracion_adicional'] ?? null;
            $pedido->gastronomia = (bool) ($datos['gastronomia'] ?? false);
            $pedido->retorno_origen = (bool) ($datos['retorno_origen'] ?? false);

            $garantia = $datos['envia_dinero_monto'] ?? null;
            $pedido->garantia = is_numeric($garantia) ? Pedido::comoMonto((string) $garantia) : null;
            $pedido->valor = $cotizacion['costo'];

            // ⚠️ Un pedido de esta API no tiene cliente: lo carga un tercero, no un comercio
            // de la base. `cliente_id` queda en null, que es el caso del 57% de los pedidos.
            $pedido->cliente_id = null;
            $pedido->user_id = $cuenta->id;

            /*
            | ⚠️ **NO va «Cotizado» acá, aunque el nombre parezca el correcto.** En este
            | sistema «Cotizado» significa «el operador le puso precio y se espera que el
            | CLIENTE lo acepte desde la app», y un pedido de esta API no tiene cliente
            | asociado: nadie podría aceptarlo nunca, así que quedaría ahí para siempre y
            | fuera de la lista de espera. Nace «Aceptado» cuando el precio salió —igual que
            | un pedido de la app de clientes, que también llega confirmado por quien lo
            | carga— y «Sin asignar» cuando no, que es donde caían todos hasta el 2026-08-28.
            | Los dos aparecen en la lista de espera, que es lo que hace falta para que
            | alguien le asigne un cadete.
            */
            $pedido->estado = $cotizacion['costo'] === null
                ? Pedido::ESTADO_SIN_ASIGNAR
                : Pedido::ESTADO_ACEPTADO;

            $pedido->plataforma_origen = Pedido::PLATAFORMA_API;

            // Lo que el consumidor llama a este pedido. Null cuando no mandó ninguna: el
            // índice único es parcial justamente para que eso no choque consigo mismo.
            $pedido->referencia_externa = $referencia;

            $pedido->save();

            /*
            | Y el recorrido, que acá sale gratis: la cotización devuelve las ubicaciones ya
            | resueltas —por eso las devuelve, ver `CotizacionDeViaje`—, así que guardar las
            | coordenadas y el `place_id` no cuesta ninguna llamada más.
            |
            | ⚠️ La localidad es **la que devolvió Google**, no la que declaró el consumidor.
            | Las dos tienen que coincidir para llegar hasta acá —`CotizacionDeViaje` rechaza
            | el viaje cuando no—, y de las dos ésta es la verificada.
            |
            | ⚠️ `calle_altura` y `depto` quedan en null, y no es un olvido: esta API recibe la
            | dirección como un texto libre de hasta 255 caracteres y no tiene campo de depto,
            | así que no hay de dónde sacar una «calle y altura» de 40 sin cortar a ciegas. El
            | texto completo está en `direccion` y `destino`, como siempre.
            |
            | ⚠️ Y cuando Google no contestó, `$cotizacion[$extremo]` es null: ahí no se escribe
            | parada, porque una fila sin dirección desarmada y sin coordenadas no diría nada.
            | Ese extremo queda igual que el de un pedido del panel, y por eso los dos se
            | registran por separado: puede resolverse uno y no el otro, y el `orden` es lo que
            | hace que una sola parada no se confunda con «de acá salió».
            |
            | Va después del `save()` porque una parada es una fila hija y necesita el
            | `pedido_id`.
            */
            foreach ([ParadaPedido::ORDEN_DEL_ORIGEN => 'origen', ParadaPedido::ORDEN_DEL_DESTINO => 'destino'] as $orden => $extremo) {
                $pedido->ponerLaParada(
                    $orden,
                    calleAltura: null,
                    depto: null,
                    localidad: $cotizacion[$extremo]?->localidad,
                    ubicacion: $cotizacion[$extremo],
                );
            }

            LogEstadoPedido::registrar($pedido, LogEstadoPedido::API, userId: $cuenta->id);

            // `numero` lo escribe PostgreSQL al insertar.
            return $pedido->refresh();
        };

        /*
        | El reintento que llega mientras el original todavía corre.
        |
        | ⚠️ **Es el caso que la consulta de más arriba no puede atrapar, y es justo el que
        | pasa**: cuando a un cliente se le vence el timeout, su primera petición sigue viva
        | del lado del servidor —hasta quince segundos esperando a Google—, así que las dos
        | buscan antes de que cualquiera haya insertado y las dos deciden crear. Lo único que
        | las separa es el índice único, que deja entrar a una.
        |
        | La que pierde no es un error del consumidor: su pedido existe, lo creó su otra
        | petición. Se busca de nuevo y se devuelve ése.
        |
        | ⚠️ Y si el choque no fue por la referencia, se vuelve a tirar. Tragar una violación
        | de unicidad cualquiera sería contestar 200 sin haber creado nada.
        */
        try {
            $pedido = DB::transaction($crear);
        } catch (UniqueConstraintViolationException $e) {
            $yaCreado = $referencia === null ? null : self::elDeLaReferencia($cuenta, $referencia);

            if ($yaCreado === null) {
                throw $e;
            }

            Log::info('Alta por API simultánea: la resolvió el índice único', [
                'user_id' => $cuenta->id,
                'pedido_id' => $yaCreado->id,
                'numero' => $yaCreado->numero,
            ]);

            return self::elPedido($yaCreado, distancia: null);
        }

        return self::elPedido($pedido, $cotizacion['distancia']);
    }

    /**
     * El pedido ya creado, en la forma en la que esta API lo contesta.
     *
     * ⚠️ **Un reenvío contesta 200 con el pedido original, no 409.** Para el consumidor el
     * resultado es el mismo —su pedido existe y es ése— y no tiene que escribir una rama
     * distinta para un caso que, desde su lado, no se distingue de un éxito: su primera
     * petición puede haber llegado perfectamente y haberse perdido sólo la respuesta.
     *
     * ⚠️ **Lo único que un reenvío no puede devolver es `distancia`**, porque no se guarda en
     * ninguna columna: era un dato de la cotización, no del pedido. Viene en null. Quien la
     * necesite la tiene en la respuesta del alta que sí llegó, o la vuelve a pedir por
     * `pedidos/cotizar`, que no crea nada.
     */
    protected static function elPedido(Pedido $pedido, ?int $distancia): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'pedido' => new PedidoDeLaApi($pedido),
            'distancia' => $distancia,
        ]);
    }

    /**
     * El pedido que esa cuenta ya creó con esa referencia, si existe.
     *
     * ⚠️ **Busca exactamente lo que el índice único cubre**: de esa cuenta y sin borrar. Si
     * mirara también los borrados encontraría pedidos que el índice no protege, y al revés
     * —si el índice incluyera los borrados y esto no— un reintento chocaría contra el índice
     * y después no encontraría nada que devolver, que es un 500. Las dos condiciones tienen
     * que decir lo mismo que `pedidos_referencia_externa_por_cuenta`.
     */
    protected static function elDeLaReferencia(User $cuenta, string $referencia): ?Pedido
    {
        return Pedido::query()
            ->where('user_id', $cuenta->id)
            ->where('referencia_externa', $referencia)
            ->first();
    }

    /**
     * El formato de error de esta API.
     *
     * Es el mismo `{error, code}` que las apps, por una razón distinta: acá no hay un cliente
     * publicado que lo imponga, pero tener tres formatos de error en la misma API sería gratis
     * de evitar y caro de explicar.
     */
    protected static function error(string $mensaje, int $codigo): JsonResponse
    {
        return response()->json(['error' => $mensaje, 'code' => $codigo], $codigo);
    }
}
