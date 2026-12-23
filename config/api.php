<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cuántos proxies hay DESPUÉS de Cloudflare
    |--------------------------------------------------------------------------
    |
    | Es el único dato que hace falta para saber desde qué IP llega una petición, y se lee
    | por `App\Support\IpDeQuienLlama`.
    |
    | ⚠️ **No se puede adivinar y no se puede deducir de la petición.** `X-Forwarded-For` es
    | una lista a la que cada proxy le AGREGA la IP del que le habla —Cloudflare lo documenta
    | así—, y el cliente puede mandar la cabecera ya empezada. Entonces:
    |
    |     X-Forwarded-For: 9.9.9.9, 181.10.20.30, 172.70.1.1
    |                      ^ lo puso   ^ lo puso    ^ lo puso el
    |                      el cliente  Cloudflare   proxy siguiente
    |
    | La única entrada en la que el cliente no manda es la que agregó Cloudflare, y para
    | encontrarla se cuenta DESDE LA DERECHA. Cuántas sobran a la derecha depende de la
    | infraestructura, no de la petición: es este número.
    |
    | ⚠️ **Mientras esté mal, el control no deja pasar a nadie**, no al revés. Es a propósito:
    | una lista de IPs que se equivoca para el lado de dejar pasar no es un control, es un
    | adorno. Y como la lista de IPs de cada cuenta viene vacía por omisión, un número mal
    | puesto no se nota hasta que alguien carga una lista.
    |
    | ⚠️ **Cómo se mide, una sola vez, en producción**: cargarle a la cuenta de prueba una
    | lista con una IP cualquiera que no sea la suya, hacer una llamada, y leer en el
    | registro la línea «Credencial de API usada desde una IP que no está en la lista». Trae
    | la cadena entera, la cabecera de Cloudflare y el `REMOTE_ADDR`: con eso se cuenta
    | cuántas entradas hay a la derecha de la que puso Cloudflare y se pone acá.
    |
    | El 0 de por omisión dice «la última entrada de la cadena la puso Cloudflare». Si entre
    | Cloudflare y la aplicación hay un balanceador que también agrega, es 1.
    |
    */

    'proxies_despues_de_cloudflare' => (int) env('API_PROXIES_DESPUES_DE_CLOUDFLARE', 0),

    /*
    |--------------------------------------------------------------------------
    | El piso de versión de cada app
    |--------------------------------------------------------------------------
    |
    | La palanca de emergencia: por debajo de esta versión, la API de esa app contesta 426 y
    | el teléfono tiene que actualizar para seguir. Lo aplica el middleware
    | `App\Http\Middleware\VerificarVersionDeLaApp`, que se pone como `version:cadete`.
    |
    | Vacío es apagado, y es lo normal. **No es para apurar un release**: para eso la app ya
    | fuerza la actualización de Play al arrancar. Es para el día que una versión salga rota
    | de verdad y haya que sacarla de la calle sin esperar a que Play la ofrezca, que puede
    | tardar horas o, con despliegue escalonado, no ofrecerla nunca al resto.
    |
    | ⚠️ **Subirlo deja cadetes sin trabajar.** El que tenga un pedido encima lo pierde de la
    | pantalla y hay que reasignarlo desde el panel. Es el costo de la palanca, y por eso se
    | sube a mano: si esto cambiara en cada release, el primer deploy con un número de más
    | manda a todos a la tienda en el medio de la jornada.
    |
    | ⚠️ **Y antes de subirlo hay que mirar qué versiones hay en la calle**, en Cadetes del
    | panel, que es la columna que llena `DispositivoDelCadete`. Sin ese número el piso se
    | pone a ciegas: un «2.3.19» puesto sin mirar puede dejar afuera a medio parque.
    |
    | ⚠️ **Una app por clave, no un piso solo.** Son dos APK con dos ritmos de actualización:
    | la del cadete fuerza la actualización al arrancar y la del cliente no, así que el mismo
    | número no significa lo mismo en las dos. Hoy está cableada la del cadete; el día que la
    | de clientes lo necesite son una clave más acá y un `version:cliente` en su grupo de
    | rutas.
    |
    | ⚠️ **Se compara como versión, no como texto**, así que `2.3.9` es MENOR que `2.3.14`.
    | Ver `VersionDeLaApp::esAlMenos()`.
    |
    */

    'version_minima' => [
        'cadete' => env('API_VERSION_MINIMA_CADETE'),
    ],

];
