<?php

use App\Http\Requests\Api\ClienteApi\V1\CrearPedidoPorApiRequest;
use App\Models\Pedido;
use App\Providers\AppServiceProvider;
use App\Services\CredencialDeIntegracion;
use App\Support\Cobertura;
use App\Support\IpsPermitidas;
use App\Support\Monto;
use App\Support\Paquete;
use Illuminate\Support\Facades\Route;

/*
| El documento que se le entrega al tercero, comparado contra el código.
|
| ⚠️ **Un documento que se desactualiza es peor que no tener documento**: el que no lo tiene
| pregunta, y el que lo tiene mal implementa contra algo que no existe y descubre el problema
| en producción. Lo que esto fija no es la prosa —eso no se puede probar— sino **cada número y
| cada lista cerrada que el documento afirma**: si alguien cambia el tope de consultas, agrega
| una localidad o renombra un estado y no toca el documento, falla acá.
|
| ⚠️ **No reemplaza al resto del archivo de pruebas.** `PedidosPorApiTest` fija lo que la API
| HACE; esto fija que el documento lo CUENTE bien. Son dos lectores de la misma regla, que es
| la forma que este proyecto ya usa para el listado y el servicio de una baja.
*/

/** El documento, leído una vez. */
function elDocumento(): string
{
    $ruta = base_path('docs/api-de-integracion.md');

    expect(file_exists($ruta))->toBeTrue();

    return (string) file_get_contents($ruta);
}

test('el documento existe y dice de qué API habla', function () {
    expect(elDocumento())
        ->toContain('/api/clientesapi/')
        // ⚠️ Y avisa que el prefijo viejo no es éste: alguien que lo encuentre en un correo
        // viejo tiene que hallar la respuesta en el documento y no un 404 sin explicación.
        ->toContain('/api/usersapi/');
});

// ------------------------------------------------------------------ los endpoints

test('documenta las cuatro rutas que la API expone, y ninguna de más', function () {
    /*
    | ⚠️ Es la comprobación que atrapa el olvido más caro: agregar un endpoint y no contarlo.
    | Las rutas salen del router, no de una lista escrita acá.
    */
    $documento = elDocumento();

    $rutas = collect(Route::getRoutes()->getRoutes())
        ->map(fn ($ruta): string => (string) $ruta->uri())
        ->filter(fn (string $uri): bool => str_starts_with($uri, 'api/clientesapi/'))
        ->values();

    expect($rutas)->toHaveCount(4);

    foreach ($rutas as $uri) {
        // `api/clientesapi/pedidos/{pedido}` se documenta como `pedidos/{id}`: lo que se
        // comprueba es el camino, no el nombre del parámetro.
        $camino = str_replace(['api/clientesapi/', '{pedido}', '{referencia}'], ['', '{id}', '{referencia}'], $uri);

        expect($documento)->toContain($camino);
    }
});

test('documenta los tres permisos con el nombre exacto que se emite', function () {
    $documento = elDocumento();

    foreach (array_keys(CredencialDeIntegracion::PERMISOS) as $permiso) {
        expect($documento)->toContain($permiso);
    }
});

// ------------------------------------------------------------------- las listas

test('documenta las cinco localidades de la cobertura, tal cual', function () {
    // ⚠️ Con tilde: la comparación del servidor es por texto exacto, así que una localidad mal
    // copiada en el documento es un 422 que el tercero no va a saber explicar.
    $documento = elDocumento();

    expect(Cobertura::localidades())->toHaveCount(5);

    foreach (Cobertura::localidades() as $localidad) {
        expect($documento)->toContain($localidad);
    }

    expect($documento)->toContain(Cobertura::provincia());
});

test('documenta las dos listas cerradas del paquete', function () {
    $documento = elDocumento();

    foreach ([...Paquete::TIPOS, ...Paquete::PESOS] as $valor) {
        expect($documento)->toContain($valor);
    }
});

test('documenta todos los estados que una consulta puede devolver', function () {
    /*
    | ⚠️ **La lista tiene que estar completa o no sirve.** Un consumidor compara contra estos
    | valores; uno que falte es una rama que su código no va a tener. Y están los ocho a
    | propósito, `Cotizado` incluido: el documento explica por qué ése no lo va a ver en un
    | pedido suyo, que es mejor que no mencionarlo.
    */
    $documento = elDocumento();

    $estados = collect((new ReflectionClass(Pedido::class))->getConstants())
        ->filter(fn (mixed $valor, string $nombre): bool => str_starts_with($nombre, 'ESTADO_'))
        ->filter(fn (mixed $valor): bool => is_string($valor));

    expect($estados)->toHaveCount(8);

    foreach ($estados as $estado) {
        expect($documento)->toContain('`'.$estado.'`');
    }
});

// -------------------------------------------------------------------- los números

test('documenta los topes por minuto que están configurados', function (int $tope) {
    // ⚠️ Con «por minuto» pegado y no el número suelto: un `toContain('60')` lo cumpliría
    // cualquier id o cualquier precio que ande por el documento, así que no probaría nada.
    expect(elDocumento())->toContain($tope.' por minuto');
})->with([
    'el general' => [AppServiceProvider::PEDIDOS_POR_MINUTO],
    'el de las consultas' => [AppServiceProvider::CONSULTAS_DE_LA_API_POR_MINUTO],
]);

test('documenta el tope de los montos como lo lee una persona', function () {
    // Con puntos y coma, que es como está en el mensaje de error que el tercero va a recibir.
    expect(elDocumento())->toContain(Monto::comoTexto(Monto::maximo()));
});

test('documenta el largo de la referencia y el de la dirección', function () {
    // Con la unidad pegada, por lo mismo que los topes de arriba.
    expect(elDocumento())
        ->toContain('Hasta '.Pedido::LARGO_DE_REFERENCIA_EXTERNA.' caracteres')
        ->toContain('Hasta '.CrearPedidoPorApiRequest::largoMaximoDeDireccion().' caracteres');
});

test('documenta cuántas IP entran en la lista de una cuenta', function () {
    // ⚠️ Con la unidad pegada, por lo mismo que los topes: un «20» suelto lo cumple cualquier
    // cosa. Y el tope importa para el que integra, porque si tiene más salidas que eso la
    // respuesta es un rango y no una lista.
    expect(elDocumento())->toContain(IpsPermitidas::MAXIMO.' direcciones');
});

test('documenta los 180 días de inactividad de la credencial', function () {
    // ⚠️ Es el dato que una integración estacional necesita y que no se deduce de nada: la
    // credencial se muere sola y recuperarla es manual.
    $dias = (int) (config('sanctum.inactivity_expiration') / 60 / 24);

    expect($dias)->toBe(180)
        ->and(elDocumento())->toContain('180 días');
});

// ------------------------------------------------- las decisiones, no los detalles

test('dice las cosas que un consumidor no puede adivinar', function (string $tema, string $texto) {
    /*
    | ⚠️ **Son las que, si faltan, el tercero se entera en producción.** No se comprueba la
    | redacción sino que el tema esté: cada una salió de una tarjeta del lote y de una decisión
    | que se tomó a sabiendas, no de un detalle de implementación.
    */
    expect(elDocumento())->toContain($texto);
})->with([
    // El precio nunca se recibe, y la cotización no queda reservada.
    'el precio lo calcula el servidor' => ['precio', 'se ignora'],
    'la cotización no se reserva' => ['cotización', 'no se reserva'],
    // El alta puede crear el pedido sin precio si el mapa está caído.
    'el costo puede venir null' => ['costo null', 'costo` puede venir `null`'],
    // Un reintento sin referencia duplica el pedido.
    'la referencia evita el duplicado' => ['idempotencia', 'referencia_externa'],
    // Y un pedido puede aparecer cancelado sin que el tercero lo cancele.
    'el cancelado que no pidió' => ['cancelación ajena', 'sin que vos lo canceles'],
    /*
    | ⚠️ **Y que un 403 puede no ser de permisos.** Es la que se agregó con la lista de IP: si
    | el documento no lo dice, el tercero que recibe un 403 el día que cambia de servidor
    | regenera la credencial —que es lo que un 403 de permisos sugiere—, y así se queda sin la
    | que tenía y sigue sin entrar.
    */
    'el 403 que no es de permisos' => ['IP no autorizada', 'una IP que no está en tu lista'],
    'y que ese 403 no se arregla regenerando' => ['no regenerar', 'No regeneres la credencial'],
]);

test('y avisa que la lista de IP no sirve si las salidas rotan', function () {
    /*
    | ⚠️ Es la mitad de la decisión que el consumidor tiene que tomar, y la que no se le puede
    | preguntar desde acá: si su proveedor rota las IP de salida, pedir el control es
    | garantizarse un corte en el próximo despliegue. Decirle sólo que el control existe sería
    | venderle un problema.
    */
    expect(elDocumento())
        ->toContain('no pidas esto')
        ->toContain('CIDR');
});

test('y avisa que el alta puede tardar quince segundos', function () {
    // ⚠️ Es la causa del duplicado: tres llamadas al mapa con su espera cada una. Sin este
    // dato, un timeout de diez segundos parece una decisión razonable.
    expect(elDocumento())
        ->toContain('quince segundos')
        ->toContain('Retry-After');
});
