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
use Illuminate\Http\Request;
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
 * ⚠️ **Y desde API 4/7 también se puede leer.** Hasta entonces el tercero daba de alta el
 * pedido y no sabía nunca más nada: `GET pedidos` contestaba 405 y `GET pedidos/{id}`, 404.
 * Para una API sin tráfico desde 2021 alcanzaba; para una integración productiva no, porque
 * el consumidor no podía enterarse de que se asignó, de que se entregó, **ni de cuánto
 * salió** cuando el pedido entró sin precio porque el mapa estaba caído — y ese caso existe
 * a propósito, acá abajo.
 *
 * ⚠️ **Se consulta, no se avisa.** Se evaluó un webhook y se descartó por ahora: trae
 * reintentos, firma del payload, qué hacer cuando la URL del tercero está caída, y una
 * llamada saliente en el camino de cada cambio de estado. Si el polling resulta insuficiente
 * en uso, el webhook es su propia tarjeta.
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

            /*
            | ⚠️ **Lo que ya estaba resuelto se conserva, y antes se tiraba.** Acá decía
            | `$cotizacion = $sinCotizar`, que pisa `origen` y `destino` con null: cuando lo
            | que se caía era la RUTA —no la geocodificación—, los dos extremos ya habían
            | vuelto con sus coordenadas y su `place_id`, y se descartaban. El pedido se
            | guardaba **sin ninguna parada habiendo pagado tres llamadas a Google**, y esas
            | paradas son lo que después deja recotizarlo desde el panel sin volver a
            | geocodificar y lo que lo hace repetible: un pedido nacido en una caída de
            | Directions quedaba tan pelado como uno de 2020.
            |
            | Con Google entero caído siguen siendo null los dos, que es lo correcto, y el
            | pedido entra sin paradas.
            */
            $cotizacion = [...$sinCotizar, 'origen' => $e->origen, 'destino' => $e->destino];

            Log::warning('Alta por API sin cotización automática', [
                'user_id' => $cuenta->id,
                'motivo' => $e->getMessage(),
                // Qué se alcanzó a resolver antes de la caída: distingue «se cayó la
                // geocodificación» de «se cayó la ruta» sin tener que deducirlo.
                'extremos_resueltos' => array_keys(array_filter([
                    'origen' => $e->origen !== null,
                    'destino' => $e->destino !== null,
                ])),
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

            /*
            | Qué lleva el paquete.
            |
            | ⚠️ **Antes se recibían y se tiraban**: el alta contestaba 200 y los tres
            | quedaban en null, así que el pedido llegaba al cadete sin decir qué iba a llevar
            | ni cuánto pesaba y el consumidor creía haberlo mandado. Las tres columnas ya
            | existían y la app de clientes las usa; lo único que faltaba era leerlas acá.
            */
            $pedido->tipo_paquete = $datos['tipo_paquete'] ?? null;
            $pedido->peso_paquete = $datos['peso_paquete'] ?? null;

            $declarado = $datos['valor_declarado'] ?? null;
            $pedido->valor_declarado = is_numeric($declarado)
                ? Pedido::comoMonto((string) $declarado)
                : null;

            /*
            | A quién se le factura.
            |
            | ⚠️ **Antes era null a propósito y esa decisión se dio vuelta en API 5/7.** El
            | comentario decía «un pedido de esta API no tiene cliente: lo carga un tercero, no
            | un comercio de la base». Mientras la API no tuvo tráfico no molestó; con un
            | tercero productivo sí: sus pedidos no salían en ningún reporte por cliente y no
            | había dónde atar la facturación.
            |
            | ⚠️ **Y lo decide la credencial, no el cuerpo de la petición.** El tercero no
            | elige a quién imputar: sale de la cuenta con la que entró. Si viniera en el
            | cuerpo habría que decidir y validar quién puede imputarle a quién, o un tercero
            | carga pedidos a nombre de otro comercio.
            |
            | Queda en null sólo si la cuenta no tiene cliente asignado, que para una cuenta
            | nueva ya no puede pasar —el panel lo exige— pero sí en las cuatro cuentas
            | `cliente_api` que venían de antes. Un pedido sin cliente sigue entrando: perder
            | el alta sería peor que no saber a quién facturarle.
            */
            $pedido->cliente_id = $cuenta->cliente_asignado_id;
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
     * El estado de un pedido, por nuestro id.
     *
     * ⚠️ **Un pedido de otra cuenta contesta 404 y no 403.** Es un id correlativo en la URL:
     * un 403 confirmaría que ese pedido existe, y con eso se recorre la tabla contando
     * pedidos ajenos. El mismo criterio que ya aplican los tres endpoints de la app de
     * clientes, y el motivo por el que SEC-15 fue lo que fue.
     *
     * ⚠️ **No hay `Route::model` ni binding implícito**, y eso es lo que hace que el 404 sea
     * por construcción y no por acordarse: el binding buscaría el pedido por id y recién
     * después habría que comprobar de quién es, así que el día que alguien olvide esa segunda
     * línea el endpoint pasa a contestar pedidos ajenos. Acá la consulta no puede encontrar lo
     * que no es de esa cuenta.
     */
    public function show(Request $peticion, int $pedido): JsonResponse
    {
        $cuenta = $peticion->user();

        if (! $cuenta instanceof User) {
            return self::error('No hay una cuenta autenticada.', 401);
        }

        $suyo = Pedido::query()
            ->where('user_id', $cuenta->id)
            ->whereKey($pedido)
            ->first();

        return $suyo === null
            ? self::error('No existe ese pedido.', 404)
            : self::elPedido($suyo, distancia: null);
    }

    /**
     * El mismo estado, pero por la referencia que le puso el consumidor.
     *
     * ⚠️ **Existe para que el tercero no tenga que guardar nuestro id.** Es la otra mitad de
     * por qué la referencia de API 3/7 es un campo del cuerpo y no una cabecera
     * `Idempotency-Key`: una cabecera sirve para desduplicar y nada más, un campo además se
     * puede consultar.
     *
     * ⚠️ Busca lo mismo que el índice único: de esa cuenta y sin borrar. O sea que **de un
     * pedido cancelado la referencia deja de encontrar nada**, que es coherente con que
     * cancelarlo libere la referencia para volver a usarla. Ver la migración.
     */
    public function porReferencia(Request $peticion, string $referencia): JsonResponse
    {
        $cuenta = $peticion->user();

        if (! $cuenta instanceof User) {
            return self::error('No hay una cuenta autenticada.', 401);
        }

        // El mismo recorte que al dar de alta: si no, `" A-1"` no encontraría el pedido que
        // se guardó como `"A-1"` y el consumidor concluiría que no existe.
        $suyo = self::elDeLaReferencia($cuenta, trim($referencia));

        return $suyo === null
            ? self::error('No existe un pedido con esa referencia.', 404)
            : self::elPedido($suyo, distancia: null);
    }

    /**
     * El pedido ya creado, en la forma en la que esta API lo contesta.
     *
     * ⚠️ **Un reenvío contesta 200 con el pedido original, no 409.** Para el consumidor el
     * resultado es el mismo —su pedido existe y es ése— y no tiene que escribir una rama
     * distinta para un caso que, desde su lado, no se distingue de un éxito: su primera
     * petición puede haber llegado perfectamente y haberse perdido sólo la respuesta.
     *
     * ⚠️ **`distancia` sólo la trae el alta que de verdad creó el pedido**, porque no se
     * guarda en ninguna columna: era un dato de la cotización, no del pedido. Un reenvío y
     * una consulta la devuelven en null. Quien la necesite la tiene en la respuesta del alta
     * que sí llegó, o la vuelve a pedir por `pedidos/cotizar`, que no crea nada.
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
