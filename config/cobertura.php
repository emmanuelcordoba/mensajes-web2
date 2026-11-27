<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Área de cobertura
    |--------------------------------------------------------------------------
    |
    | Qué direcciones acepta el sistema. Lo usan la API de integración —`clientesapi`—, que
    | recibe direcciones en texto libre de un tercero y tiene que decidir si están dentro
    | del área, y las direcciones guardadas del cliente, que sólo acepta verificadas y
    | dentro de la cobertura.
    |
    | El criterio es el de la app: la provincia tiene que ser exactamente «Tucumán» Y la
    | localidad tiene que estar en la lista. No alcanza con una de las dos.
    |
    | ⚠️ **Esto se lee por `App\Support\Cobertura` y no con `config()` suelto.** Ahí está el
    | porqué de cada decisión de forma, y es también lo que la app pide por
    | `GET v2/clientesapp/configuracion` en vez de tenerlo escrito adentro.
    |
    | ⚠️ **La app publicada todavía tiene su propia copia escrita a mano** —`alta.page.ts:39`
    | y `:324`, `modal-direccion.page.ts:22-23`—, así que hasta que salga una versión que lea
    | el endpoint siguen siendo dos copias: si cambian las localidades hay que tocar los dos
    | lados. Lo que esta tarea arregla es que la próxima vez no haya que publicar la app.
    |
    */

    'provincia' => 'Tucumán',

    'localidades' => [
        'San Miguel de Tucumán',
        'Yerba Buena',
        'Tafí Viejo',
        'Banda del Río Salí',
        'Alderetes',
    ],

    /*
    | Dónde centrar el mapa cuando todavía no hay una dirección elegida.
    |
    | Es el `CENTRO_DEL_MAPA` de `alta.page.ts:37`. No decide si una dirección entra al área;
    | está acá porque es el mismo dato con el mismo problema: moverlo no debería pedir
    | publicar la app.
    */
    'centro' => [
        'lat' => -26.82553418684252,
        'lon' => -65.22374057177582,
    ],

    /*
    | El rectángulo que sesga el buscador de direcciones, hoy escrito a mano en
    | `modal-direccion.page.ts:22-23` y pasado a Google como `locationBias`.
    |
    | ⚠️ **Sesga, no limita.** Google puede devolver un lugar de afuera igual, y quien decide
    | si entra es la provincia más la lista de arriba. Por eso es más grande que las cinco
    | localidades y no tiene por qué coincidir con ellas: su trabajo es que al escribir «San
    | Luis 300» salga primero la de Tucumán y no la de otra provincia.
    */
    'rectangulo' => [
        'suroeste' => [
            'lat' => -26.93,
            'lon' => -65.37,
        ],
        'noreste' => [
            'lat' => -26.71,
            'lon' => -64.98,
        ],
    ],

];
