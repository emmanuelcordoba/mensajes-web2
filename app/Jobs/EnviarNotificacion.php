<?php

namespace App\Jobs;

use App\Services\AccesoAFirebase;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Le manda una notificación a un teléfono, por Firebase Cloud Messaging.
 *
 * Va encolado, como en el sistema viejo: la llamada a Google tarda y el que la dispara está
 * contestándole a alguien —el operador que asigna un pedido, el cadete que acepta—. **Hace
 * falta un `queue:work` corriendo**; sin él la notificación se queda en la tabla y nunca
 * llega. Es parte del despliegue, igual que el reloj de los cinco minutos.
 *
 * ⚠️ **El `type` no se manda, y eso es lo que hace hoy el sistema viejo.** Allá cada sitio que
 * notifica escribe un `['type' => 'nuevo-pedido']`, el trait lo pasa, el trabajo lo guarda
 * en una propiedad… y `handle()` arma el cuerpo con `token` y `notification` solamente. El
 * `type` nunca sale del servidor.
 *
 * Tiene consecuencia: la app del cadete lee `notification.data.type` para decidir qué hacer
 * —con `nuevo-pedido` abre la pestaña de pedidos, con `nuevo-mensaje` enciende el globito
 * rojo del chat, y con cualquier otra cosa muestra un alerta genérico—. Como no llega, hoy
 * TODAS caen en la rama genérica. Se replica tal cual, porque mandarlo cambiaría lo que el
 * cadete ve en la mano, y el tipo viaja hasta acá para que prenderlo sea una variable de
 * entorno: `FIREBASE_ENVIAR_TIPO`.
 *
 * ⚠️ **`datos` sí sale, y no está atado a ese interruptor.** Es lo que el aviso necesita
 * para llevar a algún lado: los tres avisos al cliente mandan el id del pedido, y la app
 * abre ese pedido al tocar la notificación en vez de abrirse en la pantalla donde estaba.
 * Son dos cosas distintas con el mismo `data` de FCM, y por eso el interruptor gobierna sólo
 * al `type`: lo que apagarlo evita es cambiarle la rama a la app del cadete, que es la que
 * lee `type`. Ningún aviso al cadete manda `datos`, así que para esa app no cambia nada.
 *
 * ⚠️ **Los valores de `data` viajan como texto**, que es lo único que FCM acepta ahí: un id
 * numérico llega al teléfono como `"1234"`. La app lo lee como texto.
 *
 * ⚠️ **El canal manda sobre el sonido, no el payload.** En Android 8 y posteriores el
 * sonido y la importancia los define el canal de notificación, que vive en la app;
 * `android.notification.sound` se ignora. Por eso acá sólo viaja el `channel_id`: es el
 * servidor diciendo *por cuál* de los canales que la app declaró tiene que entrar el
 * aviso, no con qué sonido. Si el id no existe en el teléfono, Firebase cae en su canal
 * de respaldo y el aviso llega igual, con el sonido de siempre.
 *
 * ⚠️ **El certificado se verifica**, que es lo que el cliente HTTP hace por omisión. En el
 * sistema viejo estaba apagado a mano y se arregló: cualquiera en el camino podía hacerse
 * pasar por Google y quedarse con el token de la cuenta de servicio, que viaja en la
 * cabecera. Ver SEC-16.
 *
 * ⚠️ **El token del dispositivo no se escribe en ningún log**: identifica al teléfono de una
 * persona. El sistema viejo ya tenía ese cuidado y se mantiene.
 */
class EnviarNotificacion implements ShouldQueue
{
    use Queueable;

    /** Cuánto se espera a Google antes de dar el envío por perdido. */
    public const SEGUNDOS_DE_ESPERA = 10;

    /**
     * @param  array<string, string>  $datos  Lo que el aviso lleva adentro para que la app
     *                                        sepa a dónde ir. Ver el comentario de arriba.
     * @param  string|null  $canal  El canal de notificación de Android por el que tiene que
     *                              entrar el aviso. Nulo = el que la app haya declarado por
     *                              omisión en su manifiesto.
     */
    public function __construct(
        public string $token,
        public string $titulo,
        public string $cuerpo,
        public ?string $tipo = null,
        public array $datos = [],
        public ?string $canal = null,
        public bool $insistente = false,
    ) {}

    public function handle(): void
    {
        $url = AccesoAFirebase::url();
        $acceso = AccesoAFirebase::token();

        if ($url === null || $acceso === null) {
            // `AccesoAFirebase` ya dejó dicho en el log qué falta.
            return;
        }

        try {
            $respuesta = Http::withToken($acceso)
                ->timeout(self::SEGUNDOS_DE_ESPERA)
                ->post($url, ['message' => $this->mensaje()]);
        } catch (Throwable $e) {
            // ⚠️ Sin el token del dispositivo.
            Log::warning('No se pudo enviar la notificación', ['error' => $e->getMessage()]);

            return;
        }

        if ($respuesta->failed()) {
            // ⚠️ El sistema viejo sólo mira si curl falló, así que un token de dispositivo
            // vencido —que Firebase contesta con un 404 UNREGISTERED— se pierde sin dejar
            // rastro. Esto no cambia el comportamiento: sólo deja de ser invisible.
            Log::warning('Firebase rechazó la notificación', [
                'estado' => $respuesta->status(),
                'error' => $respuesta->json('error.status'),
            ]);
        }
    }

    /**
     * El cuerpo que espera FCM v1.
     *
     * @return array<string, mixed>
     */
    protected function mensaje(): array
    {
        $mensaje = ['token' => $this->token];
        $data = $this->datos;

        if ($this->insistente) {
            // ⚠️ **Sin bloque `notification`, a propósito.** Es la condición para que el
            // aviso suene hasta que lo atiendan. Si el mensaje trae ese bloque, Firebase
            // dibuja la notificación por su cuenta y, con la app en segundo plano, el
            // servicio de la app NO se entera: no hay dónde poner FLAG_INSISTENT, que es
            // lo único que hace que Android repita el sonido. Ver `ServicioDeMensajes.java`
            // en la app del cadete.
            //
            // ⚠️ Y por eso el título y el cuerpo bajan a `data`: ya no hay bloque que los
            // lleve, y el que arma la notificación ahora es el teléfono.
            //
            // ⚠️ **Quién decide esto NO es este trabajo**, es
            // `NotificacionesAlTelefono::nuevoPedido()`, mirando la versión que tiene el
            // cadete en la mano. Mandarle data-only a una app sin servicio nativo es
            // mandarle NADA: no suena poco, no llega.
            $data['canal'] = $this->canal;
            $data['titulo'] = $this->titulo;
            $data['cuerpo'] = $this->cuerpo;
        } else {
            $mensaje['notification'] = [
                'title' => $this->titulo,
                'body' => $this->cuerpo,
            ];
        }

        if ($this->canal !== null) {
            $mensaje['android'] = [
                // Que Android lo despierte aunque esté en Doze. Un aviso de prioridad
                // normal se puede quedar esperando a la próxima ventana de
                // mantenimiento, que con la pantalla apagada son minutos, y un pedido
                // que se avisa cinco minutos tarde ya se perdió: el reloj para
                // confirmarlo es de cinco. Y además es la prioridad la que hace que FCM
                // levante el proceso para el servicio nativo.
                'priority' => 'high',
            ];

            if (! $this->insistente) {
                // El aviso lo dibuja Firebase, así que hay que decirle por cuál canal.
                // Cuando es insistente lo dibuja la app, que elige el canal ella con el
                // `canal` que viaja en `data`.
                $mensaje['android']['notification'] = ['channel_id' => $this->canal];
            }
        }

        if ($this->tipo !== null && self::seEnviaElTipo()) {
            $data['type'] = $this->tipo;
        }

        if ($data !== []) {
            $mensaje['data'] = $data;
        }

        return $mensaje;
    }

    /** El interruptor, que vive en `config/services.php` con el porqué entero. */
    public static function seEnviaElTipo(): bool
    {
        return (bool) config('services.firebase.enviar_el_tipo', false);
    }
}
