<?php

namespace App\Http\Controllers\Api\ClienteApp\V2;

use App\Http\Controllers\Api\ClienteApp\V1\ControladorDeLaApp;
use App\Support\Cobertura;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lo que la app necesita saber del servidor y hoy tiene escrito adentro.
 *
 * Por ahora es el área de cobertura. La app publicada la tiene duplicada a mano
 * —`LOCALIDADES_CUBIERTAS` en `alta.page.ts:39`, la provincia contra el literal `'Tucumán'` en
 * la 324, y el rectángulo del buscador en `modal-direccion.page.ts:22-23`—, así que agregar
 * una localidad al área obliga a publicar en Play y esperar que todos actualicen. Mientras
 * tanto el servidor acepta una dirección que la app rechaza, o al revés.
 *
 * ## Por qué es su propio endpoint y no va en `getinicio`
 *
 * `getinicio` devuelve el carrusel de publicidades, que cambia seguido y no importa si llega
 * un rato tarde. Esto cambia casi nunca y la app tiene que poder guardarlo y seguir andando
 * sin red con la última copia que recibió. Metidos en la misma respuesta, la app tendría que
 * elegir una sola política de caché para los dos, y la que sirve para las publicidades
 * —pedirlas cada vez que se abre la pantalla— es la que no sirve acá.
 *
 * Cuesta una petición más en el arranque. Es lo que se paga.
 *
 * ## El ETag
 *
 * La respuesta lleva uno y contesta 304 cuando el cliente manda `If-None-Match` con el mismo:
 * así la app puede preguntar en cada arranque si cambió algo y pagar sólo los encabezados
 * cuando no. No hay `Cache-Control` con una ventana de frescura porque la decisión de cuánto
 * tiempo vale una copia es de la app, que es la que la persiste: inventar acá un `max-age`
 * sería imponerle un vencimiento que no pedimos.
 *
 * ⚠️ **No se devuelve el tope de direcciones guardadas**, aunque también sea configuración.
 * Ése ya viaja en la respuesta de `direcciones` —donde la pantalla que lo necesita ya está
 * pidiendo datos— y ponerlo además acá serían dos lugares que dicen lo mismo.
 */
class ConfiguracionController extends ControladorDeLaApp
{
    public function index(Request $request): JsonResponse
    {
        // El token y el rol los exige la ruta; esto deja dicho que hace falta un cliente, y es
        // lo mismo que hace `getinicio`.
        self::elCliente($request);

        $respuesta = response()->json([
            'ok' => true,
            'cobertura' => Cobertura::comoArray(),
        ]);

        // Sobre el cuerpo ya serializado: cualquier cambio en la configuración lo cambia, y
        // nada más lo cambia.
        $respuesta->setEtag(md5((string) $respuesta->getContent()));
        $respuesta->isNotModified($request);

        return $respuesta;
    }
}
