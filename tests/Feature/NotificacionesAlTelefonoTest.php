<?php

use App\Jobs\EnviarNotificacion;
use App\Models\MotivoBloqueo;
use App\Services\AccesoAFirebase;
use App\Services\NotificacionesAlTelefono;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
| Lo que el sistema le dice al teléfono de alguien.
|
| ⚠️ **Los textos son los del sistema viejo, palabra por palabra.** Son los que la gente
| viene leyendo en la mano desde años. Este archivo los fija: cambiar «Te acaban de asignar
| un nuevo pedido» por otra redacción es una decisión, no un refactor.
|
| ⚠️ Y el `type` NO se manda, igual que allá, aunque cada aviso tenga el suyo. El porqué —y lo
| que cambiaría prenderlo— está en `EnviarNotificacion` y en `config/services.php`.
|
| ⚠️ Los tres avisos al cliente SÍ mandan `data`, con el id del pedido, y eso no depende de
| ese interruptor: es lo que hace que tocar la notificación abra ese pedido. Lo que el
| interruptor evita es cambiarle la rama a la app del cadete, que es la que lee `type`.
*/

/** @return array{string, string, string|null} */
function loQueSeEncolo(): array
{
    $encolados = Queue::pushedJobs()[EnviarNotificacion::class] ?? [];

    expect($encolados)->toHaveCount(1);

    $trabajo = $encolados[0]['job'];

    return [$trabajo->titulo, $trabajo->cuerpo, $trabajo->tipo];
}

beforeEach(function () {
    Queue::fake();
});

// -------------------------------------------------------------- los textos

test('the words are the ones from the old system', function (string $metodo, array $argumentos, string $titulo, string $cuerpo, ?string $tipo) {
    NotificacionesAlTelefono::{$metodo}('token-del-telefono', ...$argumentos);

    expect(loQueSeEncolo())->toBe([$titulo, $cuerpo, $tipo]);
})->with([
    'le asignaron un pedido' => [
        'nuevoPedido', [], 'Nuevo pedido', 'Te acaban de asignar un nuevo pedido', 'nuevo-pedido',
    ],
    'le escribieron' => [
        'nuevoMensaje', [], 'Nuevo mensaje', 'Tienes un nuevo mensaje.', 'nuevo-mensaje',
    ],
    'lo desbloquearon' => [
        'desbloqueado', [], 'Desbloqueado', 'Te acaban de desbloquear.', 'desbloqueado',
    ],
    'tiene un pedido sin finalizar' => [
        'pedidoSinFinalizar', [], 'Pedido sin finalizar', 'Finalice el pedido antes de que sea bloqueado.', null,
    ],
    'perdió el pedido' => [
        'pedidoPerdido', [], 'Atención', 'Pedido perdido por no haberlo confirmado en un lapso de 5 minutos.', null,
    ],
    'al cliente, cotizado' => [
        'pedidoCotizado', [77], 'Pedido actualizado', 'Su pedido fue cotizado.', 'pedido-actualizado',
    ],
    'al cliente, en camino' => [
        'pedidoEnCamino', [77], 'Pedido actualizado', 'Su pedido está en camino.', 'pedido-actualizado',
    ],
    'al cliente, entregado' => [
        'pedidoFinalizado', [77], 'Pedido finalizado', 'Su pedido fue realizado.', 'pedido-finalizado',
    ],
]);

// -------------------------------------------- lo que el aviso lleva adentro

test('the three notices to the client carry the order, so tapping one opens it', function (string $metodo) {
    NotificacionesAlTelefono::{$metodo}('token-del-telefono', 1234);

    $trabajo = (Queue::pushedJobs()[EnviarNotificacion::class] ?? [])[0]['job'];

    // ⚠️ Texto y no número: es lo único que FCM lleva en `data`.
    expect($trabajo->datos)->toBe(['pedido' => '1234']);
})->with(['pedidoCotizado', 'pedidoEnCamino', 'pedidoFinalizado']);

test('the notices to the courier carry nothing, so that app does not change', function () {
    // Es la mitad de por qué `datos` puede salir sin interruptor: la app del cadete ramifica
    // sobre `data.type` y hoy cae siempre en la rama genérica. Si estos avisos empezaran a
    // llevar `data`, eso cambiaría en la mano de alguien.
    NotificacionesAlTelefono::nuevoPedido('token-del-telefono');

    $trabajo = (Queue::pushedJobs()[EnviarNotificacion::class] ?? [])[0]['job'];

    expect($trabajo->datos)->toBe([]);
});

test('each reason for blocking has its own words', function () {
    NotificacionesAlTelefono::bloqueado('token', MotivoBloqueo::FALTA_DE_PAGO);

    expect(loQueSeEncolo())->toBe([
        'Bloqueado',
        'Por motivo de falta de pago, pasar pronto por administración.',
        'bloqueado-'.MotivoBloqueo::FALTA_DE_PAGO,
    ]);
});

test('with a claim, the other words', function () {
    NotificacionesAlTelefono::bloqueado('token', MotivoBloqueo::RECLAMO_PEDIDO);

    expect(loQueSeEncolo()[1])->toBe('Por motivo de reclamo en pedido, pasar pronto por administración.');
});

test('with another reason, the body is what the operator typed', function () {
    // ⚠️ Por eso el campo está limitado a 120 caracteres en el formulario del panel: entra
    // en una notificación.
    NotificacionesAlTelefono::bloqueado('token', MotivoBloqueo::OTRO_MOTIVO, 'Pasá por la oficina el lunes.');

    expect(loQueSeEncolo()[1])->toBe('Pasá por la oficina el lunes.');
});

test('a block with another reason and no text still says something', function () {
    // No se llega desde el panel —el validador lo exige— pero una notificación en blanco es
    // peor que el texto de siempre.
    NotificacionesAlTelefono::bloqueado('token', MotivoBloqueo::OTRO_MOTIVO, null);

    expect(loQueSeEncolo()[1])->toBe('Pasar pronto por administración.');
});

// ------------------------------------------------------ a quién no se le avisa

test('without a token there is nobody to notify, and nothing is queued', function () {
    // ⚠️ En el sistema viejo este `if` está escrito en los nueve lugares que notifican, y en
    // uno de ellos mira una variable y la llamada usa otra. Preguntar en un solo lado es lo
    // que lo saca de los nueve.
    NotificacionesAlTelefono::nuevoPedido(null);
    NotificacionesAlTelefono::nuevoMensaje('');
    NotificacionesAlTelefono::nuevoMensaje('   ');

    Queue::assertNothingPushed();
});

// ------------------------------------------------------- cómo sale a la red

test('the body is the one FCM v1 expects, and it does not carry data', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response(['name' => 'projects/x/messages/1'])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    // ⚠️ El interruptor se fija acá y no se hereda del entorno: lo que este test comprueba
    // es la forma del cuerpo con el interruptor apagado, que es la del sistema viejo. Sin
    // esta línea, el test pasa o falla según lo que cada uno tenga en su `.env`.
    config([
        'services.firebase.proyecto' => 'nuggo-mensajescadeteria',
        'services.firebase.enviar_el_tipo' => false,
    ]);

    (new EnviarNotificacion('token-del-telefono', 'Nuevo pedido', 'Te toca', 'nuevo-pedido'))->handle();

    Http::assertSent(function ($peticion): bool {
        $cuerpo = $peticion->data();

        return $peticion->url() === 'https://fcm.googleapis.com/v1/projects/nuggo-mensajescadeteria/messages:send'
            && $peticion->hasHeader('Authorization', 'Bearer un-access-token')
            && $cuerpo['message']['token'] === 'token-del-telefono'
            && $cuerpo['message']['notification'] === ['title' => 'Nuevo pedido', 'body' => 'Te toca']
            // ⚠️ El sistema viejo arma `['token', 'notification']` y nada más: el `type` que
            // cada sitio escribe nunca sale del servidor.
            && ! array_key_exists('data', $cuerpo['message']);
    });
});

// --------------------------------------------------------------- el canal

/*
| ⚠️ **En Android 8 y posteriores el sonido lo define el canal, no el payload.** El servidor
| no manda un sonido: manda por cuál de los canales que la app declaró tiene que entrar el
| aviso. `android.notification.sound` se ignora.
|
| ⚠️ Y de los seis avisos que le llegan al cadete, **sólo el de pedido nuevo pide canal**. Los
| otros cinco caen en el canal general que la app declara en su manifiesto. Es a propósito:
| el sonido fuerte tiene que significar una sola cosa.
*/

test('the new order notice asks for the loud channel, and nothing else does', function (string $metodo, array $argumentos, ?string $canal) {
    NotificacionesAlTelefono::{$metodo}('token-del-telefono', ...$argumentos);

    $trabajo = (Queue::pushedJobs()[EnviarNotificacion::class] ?? [])[0]['job'];

    expect($trabajo->canal)->toBe($canal);
})->with([
    // ⚠️ El literal va escrito acá a propósito, y no `self::CANAL_DE_PEDIDOS`: lo que este
    // test fija es el id exacto que viaja por la red, que tiene que ser el mismo que el
    // `CANAL_DE_PEDIDOS` de la app del cadete. Un rename de un lado solo rompe esto.
    'le asignaron un pedido' => ['nuevoPedido', [], 'pedidos_v1'],
    'le escribieron' => ['nuevoMensaje', [], null],
    'lo desbloquearon' => ['desbloqueado', [], null],
    'tiene un pedido sin finalizar' => ['pedidoSinFinalizar', [], null],
    'perdió el pedido' => ['pedidoPerdido', [], null],
    'al cliente, cotizado' => ['pedidoCotizado', [77], null],
]);

test('⚠️ pedir canal manda el aviso SIN bloque notification, que es lo que lo hace sonar insistente', function () {
    // ⚠️ Es el test que sostiene el sonido repetido, y lo que fija es una AUSENCIA, que es
    // justo lo que nadie nota al refactorizar. Si el mensaje trae bloque `notification`,
    // Firebase dibuja el aviso por su cuenta y, con la app en segundo plano, el servicio de
    // la app no se entera: no hay dónde poner FLAG_INSISTENT, que es lo único que hace que
    // Android repita el sonido. El aviso seguiría llegando, y sonaría UNA vez: la falla
    // vuelve sola y en silencio.
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config(['services.firebase.proyecto' => 'proyecto']);

    (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca', 'nuevo-pedido', [], 'pedidos_v1', insistente: true))->handle();

    Http::assertSent(function ($peticion): bool {
        $mensaje = $peticion->data()['message'];

        return ! array_key_exists('notification', $mensaje)
            && $mensaje['android'] === [
                // ⚠️ `high` y no la prioridad normal: con la pantalla apagada, un aviso
                // normal puede esperar a la próxima ventana de mantenimiento de Doze, que
                // son minutos. El reloj para confirmar un pedido es de cinco. Y además es la
                // prioridad la que hace que FCM levante el proceso para el servicio.
                'priority' => 'high',
            ];
    });
});

test('⚠️ y el título y el cuerpo bajan a data, porque ya no hay bloque que los lleve', function () {
    // El que arma la notificación ahora es el teléfono, así que necesita el texto por algún
    // lado. Si esto se rompe, el cadete ve un aviso con los textos de reserva que tiene
    // `ServicioDeMensajes.java` cableados, no los que mandó la central.
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config([
        'services.firebase.proyecto' => 'proyecto',
        // ⚠️ Apagado, que es como está en producción. Es la prueba de que el aviso insistente
        // NO depende de este interruptor: `canal` viaja igual. Guiarse por `type` habría sido
        // atar el sonido del pedido a una variable que hoy está en false.
        'services.firebase.enviar_el_tipo' => false,
    ]);

    (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca', 'nuevo-pedido', ['pedido' => '1234'], 'pedidos_v1', insistente: true))->handle();

    Http::assertSent(fn ($peticion): bool => $peticion->data()['message']['data'] === [
        'pedido' => '1234',
        'canal' => 'pedidos_v1',
        'titulo' => 'Nuevo pedido',
        'cuerpo' => 'Te toca',
    ]);
});

/*
| ⚠️ **La decisión por versión, que es lo que hace que esto se pueda desplegar.**
|
| El aviso data-only lo tiene que DIBUJAR la app, y la app sabe hacerlo recién desde la
| 2.3.20. Mandárselo a una anterior no es mandarle un aviso peor: es no mandarle nada. Con
| ~234 teléfonos en la calle y Play actualizando cuando quiere, la web se despliega siempre
| antes que la app, así que sin esta decisión el despliegue deja sin avisos a todo el que
| todavía no actualizó.
|
| Estos tests son los que impiden que alguien "simplifique" el parámetro de versión.
*/

test('⚠️ de la 2.3.20 para arriba el aviso va insistente, y de ahí para abajo NO', function (?string $version, bool $insistente) {
    NotificacionesAlTelefono::nuevoPedido('token-del-telefono', $version);

    $trabajo = (Queue::pushedJobs()[EnviarNotificacion::class] ?? [])[0]['job'];

    expect($trabajo->insistente)->toBe($insistente);
})->with([
    // ⚠️ `null` es el que no manda la cabecera, o sea todo lo anterior a la 2.3.14: tiene
    // que quedar del lado viejo, que es justo el que no sabe dibujar nada.
    'no manda versión' => [null, false],
    'una anterior al canal' => ['2.3.14', false],
    'la del canal, sin servicio nativo' => ['2.3.19', false],
    'la primera que lo sabe dibujar' => ['2.3.20', true],
    'una posterior' => ['2.4.0', true],
    // ⚠️ Se compara como versión y no como texto: para PHP '2.3.9' >= '2.3.20' es
    // verdadero, porque el 9 le gana al 2 carácter por carácter. Al revés de lo que hace
    // falta, y sin este caso el error no se ve.
    'la 2.3.9 es MENOR que la 2.3.20' => ['2.3.9', false],
    'cualquier cosa que no sea una versión falla cerrado' => ['vaya uno a saber', false],
]);

test('⚠️ pero el canal lo pide igual, así que el que no actualizó sigue escuchando el sonido nuevo', function (?string $version) {
    // La versión decide la FORMA del mensaje, no el canal. El cadete en 2.3.19 ya tiene
    // `pedidos_v1` creado y sigue recibiendo el aviso de Firebase por ese canal, sonando una
    // vez. Perder eso sería cambiar una mejora a medias por un retroceso.
    NotificacionesAlTelefono::nuevoPedido('token-del-telefono', $version);

    $trabajo = (Queue::pushedJobs()[EnviarNotificacion::class] ?? [])[0]['job'];

    expect($trabajo->canal)->toBe('pedidos_v1');
})->with(['sin versión' => [null], 'vieja' => ['2.3.19'], 'nueva' => ['2.3.20']]);

test('⚠️ y con el aviso NO insistente el canal viaja como siempre, en android.notification', function () {
    // El que dibuja es Firebase, así que hay que decirle por cuál canal. Es el aviso que
    // recibe hoy el parque entero y el que va a seguir recibiendo el que no actualice.
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config(['services.firebase.proyecto' => 'proyecto']);

    (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca', 'nuevo-pedido', [], 'pedidos_v1'))->handle();

    Http::assertSent(function ($peticion): bool {
        $mensaje = $peticion->data()['message'];

        return $mensaje['notification'] === ['title' => 'Nuevo pedido', 'body' => 'Te toca']
            && $mensaje['android'] === [
                'priority' => 'high',
                'notification' => ['channel_id' => 'pedidos_v1'],
            ];
    });
});

test('sin canal el aviso sigue siendo el de siempre, que es como la app de clientes sigue andando', function () {
    // ⚠️ La otra mitad del cambio, y la que protege a la app de clientes: sin canal no hay
    // `android`, y el bloque `notification` TIENE que seguir estando. Esa app no tiene
    // servicio nativo que arme nada; si le llegara un aviso data-only, no mostraría nada.
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config(['services.firebase.proyecto' => 'proyecto']);

    (new EnviarNotificacion('token', 'Pedido actualizado', 'Su pedido fue cotizado.'))->handle();

    Http::assertSent(function ($peticion): bool {
        $mensaje = $peticion->data()['message'];

        return ! array_key_exists('android', $mensaje)
            && $mensaje['notification'] === [
                'title' => 'Pedido actualizado',
                'body' => 'Su pedido fue cotizado.',
            ];
    });
});

test('the switch is what puts the type on the wire', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config([
        'services.firebase.proyecto' => 'proyecto',
        'services.firebase.enviar_el_tipo' => true,
    ]);

    (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca', 'nuevo-pedido'))->handle();

    Http::assertSent(fn ($peticion): bool => $peticion->data()['message']['data'] === ['type' => 'nuevo-pedido']);
});

test('the order id goes on the wire with the switch off, which is how the app finds it', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config([
        'services.firebase.proyecto' => 'proyecto',
        // ⚠️ Apagado, que es como está en producción. Es la prueba de que las dos cosas son
        // independientes: si el `datos` quedara atado a este interruptor, el aviso llegaría
        // sin el pedido y la app volvería a abrirse donde estaba.
        'services.firebase.enviar_el_tipo' => false,
    ]);

    (new EnviarNotificacion('token', 'Pedido actualizado', 'Su pedido fue cotizado.', 'pedido-actualizado', ['pedido' => '1234']))->handle();

    Http::assertSent(fn ($peticion): bool => $peticion->data()['message']['data'] === ['pedido' => '1234']);
});

test('with the switch on, the type and the order travel together', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response([])]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config([
        'services.firebase.proyecto' => 'proyecto',
        'services.firebase.enviar_el_tipo' => true,
    ]);

    (new EnviarNotificacion('token', 'Pedido actualizado', 'Su pedido fue cotizado.', 'pedido-actualizado', ['pedido' => '1234']))->handle();

    Http::assertSent(fn ($peticion): bool => $peticion->data()['message']['data'] === [
        'pedido' => '1234',
        'type' => 'pedido-actualizado',
    ]);
});

test('without Firebase configured nothing is sent, and it is written down', function () {
    Http::fake();
    Log::spy();
    Cache::flush();
    config(['services.firebase.proyecto' => null, 'services.firebase.credenciales' => null]);

    (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca'))->handle();

    Http::assertNothingSent();

    // ⚠️ Sin esto, una instalación sin credenciales se traga todas las notificaciones en
    // silencio y nadie se entera hasta que un cadete pregunta por qué no le avisan.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje): bool => str_contains($mensaje, 'Firebase no está configurado'))
        ->once();
});

test('the warning about the missing configuration is once an hour, not once per notification', function () {
    Http::fake();
    Log::spy();
    Cache::flush();
    config(['services.firebase.proyecto' => null, 'services.firebase.credenciales' => null]);

    foreach (range(1, 5) as $ignorado) {
        (new EnviarNotificacion('token', 'Nuevo pedido', 'Te toca'))->handle();
    }

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje): bool => str_contains($mensaje, 'Firebase no está configurado'))
        ->once();
});

test('a token Firebase refuses is written down instead of disappearing', function () {
    Http::fake(['fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNREGISTERED']], 404)]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config(['services.firebase.proyecto' => 'proyecto']);
    Log::spy();

    (new EnviarNotificacion('token-vencido', 'Nuevo pedido', 'Te toca'))->handle();

    // ⚠️ El sistema viejo sólo mira si curl falló, así que un token vencido se pierde sin
    // dejar rastro. Esto no cambia qué se manda: deja de ser invisible.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje, array $contexto): bool => $mensaje === 'Firebase rechazó la notificación'
            && $contexto['estado'] === 404
            && $contexto['error'] === 'UNREGISTERED')
        ->once();
});

test('the phone token never reaches a log', function () {
    Http::fake(['fcm.googleapis.com/*' => fn () => throw new RuntimeException('se cortó la red')]);
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'un-access-token', now()->addMinutes(10));
    config(['services.firebase.proyecto' => 'proyecto']);
    Log::spy();

    (new EnviarNotificacion('EL-TOKEN-DEL-TELEFONO', 'Nuevo pedido', 'Te toca'))->handle();

    // ⚠️ Identifica el teléfono de una persona. El sistema viejo ya tenía ese cuidado.
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje, array $contexto): bool => ! str_contains(
            $mensaje.json_encode($contexto),
            'EL-TOKEN-DEL-TELEFONO',
        ))
        ->once();
});

// ------------------------------------------------------------- el access token

test('the access token is asked once and reused', function () {
    // ⚠️ El sistema viejo pide uno nuevo en CADA notificación: una ida y vuelta a Google por
    // cada aviso, firmando un JWT cada vez, para un token que dura una hora.
    Cache::flush();
    Cache::put(AccesoAFirebase::CLAVE_DEL_TOKEN, 'cacheado', now()->addMinutes(10));

    expect(AccesoAFirebase::token())->toBe('cacheado')
        ->and(AccesoAFirebase::token())->toBe('cacheado');
});

test('a failure to get the token is not cached', function () {
    // Un problema de red de un segundo no puede dejar las notificaciones apagadas 50 minutos.
    Cache::flush();
    config(['services.firebase.credenciales' => null]);

    expect(AccesoAFirebase::token())->toBeNull()
        ->and(Cache::get(AccesoAFirebase::CLAVE_DEL_TOKEN))->toBeNull();
});

test('credentials can be the whole json or a path, and a broken one is refused quietly', function () {
    Cache::flush();
    Log::spy();

    // Lo que hace falta donde no hay disco propio al que subir un archivo.
    config(['services.firebase.credenciales' => json_encode([
        'type' => 'service_account',
        'client_email' => 'x@y.iam.gserviceaccount.com',
        'private_key' => '-----BEGIN PRIVATE KEY-----\nno es una clave\n-----END PRIVATE KEY-----\n',
    ])]);
    config(['services.firebase.proyecto' => 'proyecto']);

    expect(AccesoAFirebase::estaConfigurado())->toBeTrue();

    // Y un JSON que no tiene lo que hace falta no explota: se dice y no se manda.
    config(['services.firebase.credenciales' => '{"type":"service_account"}']);

    expect(AccesoAFirebase::estaConfigurado())->toBeFalse();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje): bool => str_contains($mensaje, 'No se pudo leer'))
        ->atLeast()->once();
});

test('what is read from the credentials never reaches a log', function () {
    Cache::flush();
    Log::spy();

    config(['services.firebase.credenciales' => '{"private_key":"LA-CLAVE-PRIVADA"}']);

    // `token()` y no `estaConfigurado()`: ése pregunta primero por el proyecto y corta,
    // así que no llegaría a leer las credenciales.
    AccesoAFirebase::token();

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $mensaje, ...$resto): bool => ! str_contains(
            $mensaje.json_encode($resto),
            'LA-CLAVE-PRIVADA',
        ))
        ->atLeast()->once();
});
