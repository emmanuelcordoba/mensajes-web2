<?php

namespace App\Jobs;

use App\Models\Cadete;
use App\Models\LogEstadoPedido;
use App\Models\Pedido;
use App\Services\NotificacionesAlTelefono;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * El reloj del cadete de la app: cinco minutos para confirmar, o pierde el pedido.
 *
 * Lo encola `AsignacionDeCadete` cuando el pedido va a un cadete que está trabajando desde
 * la app. Si cuando vence sigue **Asignado a ese mismo cadete** —o sea que no lo tomó— el
 * pedido se cancela, se le saca el cadete y vuelve a la lista de espera.
 *
 * ⚠️ **Mira a quién se le dio el pedido, y no sólo el estado.** Antes la condición era
 * «sigue Asignado», a secas, y un pedido reasignado dentro de los cinco minutos moría por el
 * reloj del cadete anterior:
 *
 * ```
 * t=0  se le asigna al móvil A   → reloj A vence a t=5
 * t=1  A lo rechaza              → vuelve a la cola
 * t=2  se le asigna al móvil B   → reloj B vence a t=7
 * t=5  vence el reloj A          → ve «Asignado» y lo cancela
 * ```
 *
 * B perdía el pedido a los tres minutos de tenerlo, con el aviso de «lo perdiste» incluido y
 * sin haber hecho nada. Cada asignación tiene su reloj y ninguno se puede cancelar, así que
 * la única defensa es que cada uno sepa de quién es.
 *
 * ⚠️ **Y cancela con una escritura condicionada, no leyendo y después guardando.** Entre la
 * lectura y el `save()` entraba justo el «aceptar» del cadete: el pedido quedaba Cancelado y
 * sin cadete mientras él seguía en `con-pedido-app` con la pantalla mostrándole un pedido en
 * curso que ya no existía.
 *
 * ⚠️ **Queda un caso que esto no cubre**: al MISMO cadete se le da el pedido, lo rechaza y
 * se lo vuelven a dar dentro de los cinco minutos. El reloj viejo no se distingue del nuevo
 * y le recorta el tiempo al segundo. Cerrarlo pide marcar cada asignación con algo propio
 * —una columna, o el id del registro de estado—, y es una decisión aparte.
 *
 * ⚠️ **Necesita un worker corriendo.** `QUEUE_CONNECTION=database`, así que sin un
 * `queue:work` el pedido se queda Asignado para siempre y el cadete lo retiene sin haberlo
 * confirmado. En el sistema viejo pasa lo mismo y es parte del despliegue, no del código.
 *
 * ⚠️ Al cadete se le avisa que lo perdió, con el texto del sistema viejo. Es el único aviso
 * que sale de un trabajo encolado y no de alguien apretando un botón.
 */
class CancelarPedidoSinConfirmar implements ShouldQueue
{
    use Queueable;

    public function __construct(public Pedido $pedido, public int $cadeteId) {}

    public function handle(): void
    {
        $cancelado = Pedido::query()
            ->whereKey($this->pedido->id)
            ->where('estado', Pedido::ESTADO_ASIGNADO)
            ->where('cadete_id', $this->cadeteId)
            ->update(['estado' => Pedido::ESTADO_CANCELADO, 'cadete_id' => null]);

        if ($cancelado === 0) {
            return;
        }

        // Se relee de la base: entre que se encoló y ahora pasaron cinco minutos. Y el
        // cadete aparte, porque la fila ya no lo nombra: el log quiere decir quién lo perdió.
        $pedido = Pedido::find($this->pedido->id);
        $cadete = Cadete::find($this->cadeteId);

        if ($pedido === null) {
            return;
        }

        // ⚠️ Sin `user_id`: esto no lo hace nadie, lo hace el reloj. El método viejo sacaba
        // el usuario de `Auth`, que desde un trabajo encolado no existe, así que quedaba en
        // null sin que nadie lo decidiera. Acá queda en null porque se decide que quede.
        LogEstadoPedido::registrar($pedido, LogEstadoPedido::WEB, $cadete);

        NotificacionesAlTelefono::pedidoPerdido($cadete?->fcm_token);
    }
}
