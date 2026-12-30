<?php

namespace App\Services;

use App\Jobs\EnviarNotificacion;
use App\Models\MotivoBloqueo;
use App\Support\VersionDeLaApp;

/**
 * Todo lo que el sistema le dice al teléfono de alguien.
 *
 * Es el trait `FirebaseCloudMessaging` del sistema viejo, con los textos que estaban
 * desparramados en los nueve lugares que notifican. Están acá por dos razones.
 *
 * ⚠️ **Cada método acepta un token NULO y no hace nada.** En el sistema viejo cada sitio
 * escribe su propio `if ($cadete->fcm_token)` —nueve veces—, y en uno de ellos el `if` mira
 * una variable y la llamada usa otra. Preguntar en un solo lado es lo que saca ese `if` de
 * los nueve sitios: el que avisa dice a quién le avisa, no si puede.
 *
 * ⚠️ **Y los textos son los del sistema viejo, palabra por palabra.** Son los que la gente
 * viene leyendo en la mano desde años: «Te acaban de asignar un nuevo pedido», no «Tenés un
 * pedido nuevo». Hay un test que los fija.
 *
 * El `type` de cada una viaja hasta el trabajo y **hoy no sale del servidor**, igual que
 * allá; el porqué y el interruptor están en `EnviarNotificacion`.
 */
class NotificacionesAlTelefono
{
    /**
     * El canal de Android por el que entra el aviso de pedido asignado, con su sonido
     * propio y sonando más fuerte y más largo que el resto.
     *
     * ⚠️ **Tiene que coincidir con `CANAL_DE_PEDIDOS` en la app del cadete**, en
     * `src/app/services/notificaciones.service.ts`. Si no coincide, el aviso llega
     * igual —Firebase cae en su canal de respaldo— pero con el sonido corto de antes,
     * y nadie se entera de que se rompió salvo por la queja de los cadetes.
     *
     * ⚠️ **Lleva número de versión porque Android congela el sonido de un canal cuando
     * lo crea.** Cambiar el sonido obliga a un id nuevo, acá y allá a la vez. Y el id
     * nuevo sólo existe en los teléfonos que ya instalaron la versión que lo crea: un
     * cadete con la app vieja va a seguir cayendo en el canal de respaldo hasta que
     * actualice. Por eso esto se puede desplegar antes que la app sin romper nada.
     */
    public const CANAL_DE_PEDIDOS = 'pedidos_v1';

    /**
     * Desde qué versión de la app del cadete el aviso de pedido se manda **data-only**,
     * para que el teléfono lo arme con FLAG_INSISTENT y suene hasta que lo atiendan.
     *
     * ⚠️ **Esto no es una mejora opcional por versión: es una incompatibilidad.** Un
     * mensaje data-only lo tiene que dibujar la app, y la app lo dibuja recién desde esta
     * versión, con `ServicioDeMensajes`. Si se le manda a una anterior, el cadete **no ve
     * ni escucha nada** —no es que suene poco, no llega aviso— y nadie se entera hasta
     * que alguien pierde un pedido.
     *
     * ⚠️ Por eso también se puede desplegar la web ANTES que la app, que es el orden
     * normal acá: el que todavía no actualizó sigue recibiendo el aviso de siempre, por su
     * canal, sonando una vez.
     *
     * ⚠️ **El que no manda versión queda del lado viejo**, y tiene que ser así: `null`
     * es todo lo anterior a la 2.3.14, que es justamente lo que no sabe dibujar nada.
     * `VersionDeLaApp::esAlMenos()` ya falla cerrado con null.
     */
    public const VERSION_CON_AVISO_INSISTENTE = '2.3.20';

    // ----------------------------------------------------------------- al cadete

    /**
     * Le tocó un pedido.
     *
     * ⚠️ **Es el único aviso que pide un canal.** Los otros cinco que le llegan al cadete
     * caen en el canal general que la app declara en su manifiesto, y suenan como
     * siempre. Es a propósito: el sonido fuerte tiene que significar una sola cosa, o
     * en una semana el cadete lo ignora igual que al corto.
     */
    public static function nuevoPedido(?string $token, ?string $versionDeLaApp = null): void
    {
        self::mandar(
            $token,
            'Nuevo pedido',
            'Te acaban de asignar un nuevo pedido',
            'nuevo-pedido',
            canal: self::CANAL_DE_PEDIDOS,
            insistente: VersionDeLaApp::esAlMenos($versionDeLaApp, self::VERSION_CON_AVISO_INSISTENTE),
        );
    }

    /** La central le escribió por el chat. */
    public static function nuevoMensaje(?string $token): void
    {
        self::mandar($token, 'Nuevo mensaje', 'Tienes un nuevo mensaje.', 'nuevo-mensaje');
    }

    /**
     * Le bloquearon la cuenta, con el motivo.
     *
     * ⚠️ Con «otro motivo» el cuerpo es **el texto que escribió el operador**, y por eso ese
     * campo está limitado a 120 caracteres en el formulario del panel: entra en una
     * notificación. Si por algún camino llegara vacío, se manda el texto de siempre en vez
     * de una notificación en blanco.
     */
    public static function bloqueado(?string $token, string $motivo, ?string $mensaje = null): void
    {
        $cuerpo = match ($motivo) {
            MotivoBloqueo::FALTA_DE_PAGO => 'Por motivo de falta de pago, pasar pronto por administración.',
            MotivoBloqueo::RECLAMO_PEDIDO => 'Por motivo de reclamo en pedido, pasar pronto por administración.',
            MotivoBloqueo::OTRO_MOTIVO => $mensaje,
            default => null,
        } ?? 'Pasar pronto por administración.';

        self::mandar($token, 'Bloqueado', $cuerpo, 'bloqueado-'.$motivo);
    }

    /** Y le levantaron el bloqueo. */
    public static function desbloqueado(?string $token): void
    {
        self::mandar($token, 'Desbloqueado', 'Te acaban de desbloquear.', 'desbloqueado');
    }

    /** Tiene un pedido en curso hace demasiado. */
    public static function pedidoSinFinalizar(?string $token): void
    {
        self::mandar($token, 'Pedido sin finalizar', 'Finalice el pedido antes de que sea bloqueado.');
    }

    /** Perdió el pedido por no confirmarlo en cinco minutos. */
    public static function pedidoPerdido(?string $token): void
    {
        self::mandar(
            $token,
            'Atención',
            'Pedido perdido por no haberlo confirmado en un lapso de 5 minutos.',
        );
    }

    /*
    |------------------------------------------------------------------ al cliente
    |
    | ⚠️ **Los tres llevan el id del pedido adentro**, para que tocar la notificación abra
    | ese pedido. Sin eso el aviso dice «Su pedido fue cotizado» y abre la app en la
    | pantalla donde estaba, que es donde el cliente ya estaba mirando. Va en `datos` y no
    | en el `type`: ver `EnviarNotificacion`, que explica por qué son dos cosas distintas.
    |
    | El id se pide aparte y no se saca de un `Pedido`, porque el que avisa ya lo tiene y
    | pasar el modelo le daría a este servicio una dependencia que no necesita.
    */

    /** Le pusieron precio al pedido que cargó desde la app. */
    public static function pedidoCotizado(?string $token, int $pedidoId): void
    {
        self::mandar($token, 'Pedido actualizado', 'Su pedido fue cotizado.', 'pedido-actualizado', $pedidoId);
    }

    /** El cadete lo aceptó y salió. */
    public static function pedidoEnCamino(?string $token, int $pedidoId): void
    {
        self::mandar($token, 'Pedido actualizado', 'Su pedido está en camino.', 'pedido-actualizado', $pedidoId);
    }

    /** Y lo entregó. */
    public static function pedidoFinalizado(?string $token, int $pedidoId): void
    {
        self::mandar($token, 'Pedido finalizado', 'Su pedido fue realizado.', 'pedido-finalizado', $pedidoId);
    }

    // ----------------------------------------------------------------------------

    /**
     * Encola el envío, si hay a quién.
     *
     * ⚠️ **`afterCommit()`**: varios de los que avisan están dentro de una transacción
     * —asignar un pedido escribe el pedido, el cadete y el cobro del saldo como una sola
     * decisión—. Un aviso de algo que después no se guardó es una mentira que ya está en el
     * teléfono de alguien. El sistema viejo no tiene transacciones en esos caminos, así que
     * allá la pregunta no existía. Fuera de una transacción esto encola igual, en el acto.
     *
     * @param  int|null  $pedidoId  El pedido del que habla el aviso, cuando habla de uno. Viaja
     *                              como texto, que es lo único que FCM lleva en `data`.
     * @param  string|null  $canal  El canal de Android por el que tiene que entrar. Nulo —que
     *                              es casi siempre— deja que entre por el que la app declara
     *                              por omisión.
     */
    protected static function mandar(
        ?string $token,
        string $titulo,
        string $cuerpo,
        ?string $tipo = null,
        ?int $pedidoId = null,
        ?string $canal = null,
        bool $insistente = false,
    ): void {
        if ($token === null || trim($token) === '') {
            return;
        }

        $datos = $pedidoId !== null ? ['pedido' => (string) $pedidoId] : [];

        EnviarNotificacion::dispatch($token, $titulo, $cuerpo, $tipo, $datos, $canal, $insistente)->afterCommit();
    }
}
