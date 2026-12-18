<?php

namespace App\Support;

use App\Models\LogEstadoPedido;
use App\Models\Pedido;
use Illuminate\Support\Carbon;

/**
 * Dónde está el cadete que lleva este pedido, como lo puede ver su cliente.
 *
 * ⚠️ **Toda la decisión de si se puede ver o no vive acá, y no en la pantalla.** Esto le
 * muestra a un comercio dónde está una persona, que además está trabajando para otros: el
 * recorte no puede depender de que una app recuerde aplicarlo. La app dibuja lo que esto
 * devuelve y nada más.
 *
 * El recorte es:
 *
 *     sólo el dueño del pedido     lo comprueba el controlador, con `PedidoDelClienteApp::esDe()`
 *     sólo «En curso»              desde que el cadete lo toma hasta que lo finaliza
 *     sólo por `HORAS_DE_VENTANA`  porque «hasta que lo finaliza» no siempre llega
 *     siempre con la antigüedad    una posición de hace 40 minutos no es «dónde está»
 *
 * ⚠️ **No agrega NADA del cadete que el cliente no viera ya.** El detalle del pedido le
 * muestra desde siempre su nombre, su móvil y su foto mientras el pedido está En curso —ver
 * `PedidoDelCliente::elCadete()`—; lo único nuevo es el par de coordenadas.
 *
 * ⚠️ **La frescura se mide con el mismo corte que el panel** (`PuntoDelCadete`), para que el
 * cliente y la oficina no cuenten los minutos distinto. Lo que cambia es qué se hace con
 * ella: el panel pinta el marcador de otro color y acá viaja como `vieja`, para que la
 * pantalla pueda decir «no se está actualizando» en vez de mentir con un pin viejo.
 */
class SeguimientoDelPedido
{
    /**
     * Cuánto tiempo, desde que el pedido pasó a En curso, se puede seguir al cadete.
     *
     * ⚠️ **Existe porque «hasta que lo finaliza» no es un final garantizado.** Medidos el
     * 2026-12-16: **855 pedidos quedaron en En curso** y nadie los finalizó nunca, sobre
     * 971.360. Sin tope, cada uno de ésos deja la posición de un cadete visible para su
     * cliente para siempre, por un viaje que terminó hace meses.
     *
     * ⚠️ Cuatro horas y no menos: de punta a punta, la mediana de un pedido es de 35 minutos
     * y el p90 de 3,5 horas. Cortar en dos dejaría sin mapa a los viajes largos de verdad,
     * que son justamente en los que el cliente más pregunta.
     */
    public const HORAS_DE_VENTANA = 4;

    /** No está En curso: o todavía no salió, o ya terminó. */
    public const MOTIVO_NO_EN_CURSO = 'no-en-curso';

    /** Está En curso hace demasiado. Ver `HORAS_DE_VENTANA`. */
    public const MOTIVO_VENCIDO = 'vencido';

    /**
     * No hay posición del cadete.
     *
     * Es el cadete que trabaja desde el panel y no tiene la app —3 de los 32 que estaban
     * trabajando el 2026-12-16—, el que nunca le dio permiso al GPS, y el que todavía no
     * mandó la primera.
     */
    public const MOTIVO_SIN_POSICION = 'sin-posicion';

    /**
     * El seguimiento de este pedido.
     *
     * El pedido tiene que venir con `cadete` y `paradas` cargados.
     *
     * @return array<string, mixed>
     */
    public static function de(Pedido $pedido): array
    {
        return [
            // Viaja siempre, aunque no haya nada que mostrar: la pantalla se repregunta sola
            // y es con esto que se entera de que el pedido se finalizó mientras miraba.
            'estado' => $pedido->estado,
            'cadete' => self::elCadete($pedido),
            'motivo' => self::elMotivo($pedido),
            'destino' => self::elDestino($pedido),
            // Para que el cartel de «no se está actualizando» use el mismo número del corte.
            'minutos_para_quedar_vieja' => PuntoDelCadete::MINUTOS_PARA_QUEDAR_VIEJA,
        ];
    }

    /** Si este pedido se puede seguir ahora mismo. */
    public static function sePuede(Pedido $pedido): bool
    {
        return self::elMotivo($pedido) === null;
    }

    /**
     * Por qué no se puede seguir, o null si se puede.
     *
     * ⚠️ El orden importa: un pedido finalizado hace un año también está fuera de la ventana,
     * y lo que hay que decir de él es que terminó.
     */
    protected static function elMotivo(Pedido $pedido): ?string
    {
        if ($pedido->estado !== Pedido::ESTADO_EN_CURSO) {
            return self::MOTIVO_NO_EN_CURSO;
        }

        if (self::vencio($pedido)) {
            return self::MOTIVO_VENCIDO;
        }

        $cadete = $pedido->cadete;

        // ⚠️ El cadete se mira aparte y no con `?->`: `Pedido::$cadete` es nullable porque
        // `Cadete` usa SoftDeletes, así que un pedido En curso cuyo cadete se dio de baja
        // llega acá sin cadete.
        if ($cadete === null || $cadete->ubicacion_lat === null || $cadete->ubicacion_lon === null) {
            return self::MOTIVO_SIN_POSICION;
        }

        return null;
    }

    /** Si ya pasó la ventana desde que el cadete lo tomó. */
    protected static function vencio(Pedido $pedido): bool
    {
        $desde = self::enCursoDesde($pedido);

        return $desde === null
            || $desde->diffInHours(now(), absolute: true) >= self::HORAS_DE_VENTANA;
    }

    /**
     * Cuándo pasó a En curso.
     *
     * ⚠️ **No está en `pedidos`: esa tabla no guarda una fecha por estado, sólo `updated_at`,
     * que se mueve con cualquier edición de la oficina.** El cuándo de cada paso está en
     * `logs_estados_pedidos`, que registra todas las transiciones —3,6 millones de filas— y
     * tiene índice por pedido.
     *
     * ⚠️ **Se toma el registro MÁS NUEVO.** Un pedido puede haber entrado a En curso más de
     * una vez, y la ventana se cuenta desde la última: contarla desde la primera dejaría sin
     * mapa a un pedido que la central reactivó.
     *
     * ⚠️ Sin registro devuelve null, que `vencio()` trata como vencido. Son los pedidos
     * anteriores al log y los que alguien movió a mano en la base; de ésos no sabemos desde
     * cuándo están así, y darlos por frescos es exactamente lo que el tope viene a evitar.
     */
    protected static function enCursoDesde(Pedido $pedido): ?Carbon
    {
        $cuando = LogEstadoPedido::query()
            ->where('pedido_id', $pedido->id)
            ->where('estado', Pedido::ESTADO_EN_CURSO)
            ->latest('id')
            ->value('created_at');

        return $cuando === null ? null : Carbon::parse($cuando);
    }

    /**
     * El cadete con su posición, o null si no hay nada que mostrar.
     *
     * ⚠️ **Son cuatro campos y ninguno dice quién es.** El nombre, el móvil y la foto ya
     * viajan en el detalle del pedido: repetirlos acá sería un segundo lugar donde recortar
     * lo que el cliente puede ver del cadete.
     *
     * @return array<string, mixed>|null
     */
    protected static function elCadete(Pedido $pedido): ?array
    {
        if (self::elMotivo($pedido) !== null) {
            return null;
        }

        // Lo comprobó `elMotivo()`, que es lo que dejó pasar a esta función.
        $cadete = $pedido->cadete;
        assert($cadete !== null);

        $minutos = PuntoDelCadete::minutosDesdeLaUltima($cadete);

        return [
            'lat' => $cadete->ubicacion_lat,
            'lon' => $cadete->ubicacion_lon,
            'hace_minutos' => $minutos,
            // Mismo criterio que el panel, incluido el «sin fecha también es vieja».
            'vieja' => $minutos === null || $minutos >= PuntoDelCadete::MINUTOS_PARA_QUEDAR_VIEJA,
        ];
    }

    /**
     * A dónde va el pedido, para que el mapa pueda dibujar el otro extremo.
     *
     * ⚠️ **Casi nunca hay.** Las coordenadas de los extremos viven en `paradas_pedidos`, que
     * la escribe el alta nueva: el 2026-12-16, 43 pedidos de 971.360 las tienen. En todos los
     * demás el mapa muestra sólo el punto del cadete, que es igual lo que se vino a mirar.
     *
     * @return array<string, mixed>|null
     */
    protected static function elDestino(Pedido $pedido): ?array
    {
        $destino = $pedido->destino();

        if ($destino === null || $destino->lat === null || $destino->lon === null) {
            return null;
        }

        return ['lat' => $destino->lat, 'lon' => $destino->lon];
    }
}
