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

];
