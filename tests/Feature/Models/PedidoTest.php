<?php

use App\Models\Cliente;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Support\Ubicacion;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| El pedido. Lo que se prueba acá es sobre todo lo que el esquema nuevo impide:
| DATA-1 —los 11.295 números repetidos— y los estados sueltos.
*/

test('the number comes from a sequence, which is what DATA-1 was about', function () {
    $primero = Pedido::factory()->create();
    $segundo = Pedido::factory()->create();

    // El sistema viejo leía el máximo de casi un millón de documentos y tenía una
    // condición de carrera: 11.295 números repetidos entre 23.524 pedidos. Una
    // secuencia es atómica.
    expect($segundo->numero)->toBe($primero->numero + 1);
});

test('the order number is deliberately not unique, because the duplicates migrate', function () {
    $primero = Pedido::factory()->create();

    // ⚠️ A diferencia de clientes.numero, la columna NO es UNIQUE: los 23.524
    // pedidos con número repetido se migran tal cual. Esta prueba está para que
    // el día que alguien agregue el UNIQUE sepa qué se rompe.
    $repetido = Pedido::factory()->create(['numero' => $primero->numero]);

    expect($repetido->numero)->toBe($primero->numero);
});

test('only the eight known states are accepted', function () {
    foreach (Pedido::ESTADOS as $estado) {
        expect(Pedido::factory()->enEstado($estado)->create()->estado)->toBe($estado);
    }

    expect(fn () => Pedido::factory()->enEstado('Entregado')->create())
        ->toThrow(QueryException::class);
});

test('only the three known origins are accepted', function () {
    expect(fn () => Pedido::factory()->create(['plataforma_origen' => 'whatsapp']))
        ->toThrow(QueryException::class);
});

test('money keeps its cents, so it is not cast to a float', function () {
    $pedido = Pedido::factory()->create(['valor' => '1234.56', 'garantia' => '0.07']);

    // NUMERIC(12,2) llega como string a propósito: castearlo a float es donde
    // aparecen los centavos perdidos.
    expect($pedido->fresh()->valor)->toBeString()->toBe('1234.56')
        ->and($pedido->fresh()->garantia)->toBe('0.07');
});

test('the recipient can come from a linked client or from a loose name', function () {
    // El 57% de los pedidos no vincula un cliente: los carga el panel con el
    // nombre suelto. No es un error a normalizar.
    $delPanel = Pedido::factory()->create(['nombre_cliente' => 'Juan Gómez']);

    expect($delPanel->cliente_id)->toBeNull()
        ->and($delPanel->nombreDelCliente())->toBe('Juan Gómez');

    $cliente = Cliente::factory()->create(['nombre' => 'Rotisería El Buen Sabor']);
    $deLaApp = Pedido::factory()->create(['cliente_id' => $cliente->id, 'nombre_cliente' => null]);

    expect($deLaApp->load('cliente')->nombreDelCliente())->toBe('Rotisería El Buen Sabor');
});

test('the client may only cancel while no cadete is involved', function () {
    // API-3: la app aceptaba y cancelaba un pedido en cualquier estado.
    foreach (Pedido::ESTADOS_QUE_EL_CLIENTE_PUEDE_CANCELAR as $estado) {
        expect(Pedido::factory()->enEstado($estado)->make()->loPuedeCancelarElCliente())->toBeTrue();
    }

    foreach ([Pedido::ESTADO_ASIGNADO, Pedido::ESTADO_EN_CURSO, Pedido::ESTADO_FINALIZADO] as $estado) {
        expect(Pedido::factory()->enEstado($estado)->make()->loPuedeCancelarElCliente())->toBeFalse();
    }
});

test('the panel queue puts the resolved ones first and the oldest waiting one next', function () {
    $viejo = Pedido::factory()->enEstado(Pedido::ESTADO_SIN_ASIGNAR)
        ->create(['updated_at' => now()->subHours(3)]);
    $nuevo = Pedido::factory()->enEstado(Pedido::ESTADO_ACEPTADO)
        ->create(['updated_at' => now()->subHour()]);
    $cancelado = Pedido::factory()->enEstado(Pedido::ESTADO_CANCELADO)
        ->create(['updated_at' => now()->subHours(5)]);
    $rechazado = Pedido::factory()->enEstado(Pedido::ESTADO_RECHAZADO)
        ->create(['updated_at' => now()->subHours(2)]);

    // Cotizado espera al cliente, no a un cadete: queda afuera, igual que en el
    // sistema viejo.
    $cotizado = Pedido::factory()->enEstado(Pedido::ESTADO_COTIZADO)->create();
    $enCurso = Pedido::factory()->enEstado(Pedido::ESTADO_EN_CURSO)->create();

    $cola = Pedido::query()->esperandoCadete()->pluck('id')->all();

    expect($cola)->toBe([
        // Los resueltos primero, el más reciente arriba.
        $rechazado->id,
        $cancelado->id,
        // Después los que esperan, el más viejo primero: es el que hay que atender.
        $viejo->id,
        $nuevo->id,
    ])
        ->and($cola)->not->toContain($cotizado->id)
        ->and($cola)->not->toContain($enCurso->id);
});

test('a soft deleted order stays out of the way but keeps its number', function () {
    $pedido = Pedido::factory()->create();
    $numero = $pedido->numero;

    $pedido->delete();

    expect(Pedido::query()->count())->toBe(0)
        ->and(Pedido::withTrashed()->first()->numero)->toBe($numero);
});

// ------------------------------------------------------------------ el recorrido

/*
| De dónde salió y a dónde fue cada pedido, desarmado y en orden. Lo que se fija acá es la
| pregunta que hay que hacerle a un pedido antes de ofrecer «repetirlo» o de mostrarlo entre
| las direcciones recientes: si tiene un punto, o si de él no quedó más que el texto.
|
| Y además la convención que hace que esto se pueda estirar a más de dos puntos sin reescribir
| nada: el origen es la parada 1 y el destino es la última.
*/

test('an order with no stops has no location to offer', function () {
    // Es el caso normal de esta tabla: los 959.973 pedidos que ya existen, los que carga el
    // panel y los que manda la app publicada.
    $pedido = Pedido::factory()->create();

    expect($pedido->paradas)->toBeEmpty()
        ->and($pedido->origen())->toBeNull()
        ->and($pedido->destino())->toBeNull();
});

test('a stop with a point names itself to Directions by place id', function () {
    $pedido = Pedido::factory()->create();

    $punto = new Ubicacion;
    $punto->placeId = 'ChIJ-el-del-origen';
    $punto->lat = -26.8255341;
    $punto->lng = -65.2237405;

    $pedido->ponerLaParada(
        ParadaPedido::ORDEN_DEL_ORIGEN,
        'San Luis 312',
        null,
        'San Miguel de Tucumán',
        $punto,
    );

    $origen = $pedido->origen()->comoUbicacion();

    // Se prefiere el place_id sobre las coordenadas, igual que en las direcciones guardadas: un
    // place_id de un comercio conoce su acceso y un par de coordenadas se engancha a la calle
    // más cercana.
    expect($origen->comoParametro())->toBe('place_id:ChIJ-el-del-origen')
        ->and($origen->lat)->toBe(-26.8255341)
        ->and($origen->localidad)->toBe('San Miguel de Tucumán')
        // ⚠️ El texto se arma de los campos de la parada, no se copia de `pedidos.direccion`:
        // para un pedido de la app da lo mismo, porque esa columna salió de estos tres valores
        // y del mismo `Direccion::armar()`.
        ->and($origen->direccionFormateada)->toBe('San Luis 312, San Miguel de Tucumán');
});

test('coordinates without a place id are still a point', function () {
    // Es lo que guarda la API de integración cuando el consumidor manda coordenadas:
    // `geocodificarCoordenadas()` descarta el place_id a propósito, porque pidió ESE punto.
    $pedido = Pedido::factory()->create();

    $parada = ParadaPedido::factory()->deLaApiDeIntegracion()->create([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_DESTINO,
        'lat' => -26.81,
        'lon' => -65.32,
        'place_id' => null,
    ]);

    expect($parada->comoUbicacion())->not->toBeNull()
        ->and($parada->comoUbicacion()->comoParametro())->toBe('-26.81,-65.32')
        // Y sin calle no hay texto que armar: el completo está en `pedidos.destino`.
        ->and($parada->comoTexto())->toBeNull();
});

test('a place id with no coordinates is not a stop worth writing', function () {
    $pedido = Pedido::factory()->create();

    $punto = new Ubicacion;
    $punto->placeId = 'ChIJ-la-mitad-inutil';

    // La mitad inútil no entra: no se puede ubicar en un mapa y quedaría como si sirviera. Y
    // como acá tampoco hay dirección desarmada, la parada no diría nada y no se escribe.
    expect($pedido->ponerLaParada(ParadaPedido::ORDEN_DEL_ORIGEN, null, null, null, $punto))->toBeNull()
        ->and($pedido->paradas)->toBeEmpty();
});

test('the table refuses half a point even if nobody goes through the model', function () {
    $pedido = Pedido::factory()->create();

    $insertar = function (array $fila) use ($pedido): Closure {
        return fn () => DB::transaction(fn () => ParadaPedido::factory()->create([
            'pedido_id' => $pedido->id,
            ...$fila,
        ]));
    };

    // Un place_id sin coordenadas.
    expect($insertar(['place_id' => 'ChIJ-sin-coordenadas', 'lat' => null, 'lon' => null]))
        ->toThrow(QueryException::class, 'paradas_pedidos_place_id_con_punto_check');

    // Media coordenada.
    expect($insertar(['lat' => -26.83, 'lon' => null, 'place_id' => null]))
        ->toThrow(QueryException::class, 'paradas_pedidos_coordenadas_check');

    // Y una fila que no dice nada: ni dirección desarmada ni punto. Es indistinguible de no
    // tener parada.
    expect($insertar(['calle_altura' => null, 'localidad' => null, 'lat' => null, 'lon' => null, 'place_id' => null]))
        ->toThrow(QueryException::class, 'paradas_pedidos_no_vacia_check');
});

test('the stop keeps the address taken apart even with no point at all', function () {
    // Es exactamente lo que manda la app publicada: calle y localidad sí, punto no.
    $pedido = Pedido::factory()->create();

    $pedido->ponerLaParada(ParadaPedido::ORDEN_DEL_ORIGEN, 'San Luis 312', '3B', 'Yerba Buena', null);

    $origen = $pedido->origen();

    expect($origen->tienePunto())->toBeFalse()
        ->and($origen->comoUbicacion())->toBeNull()
        // Pero la dirección desarmada quedó, y hasta ahora se perdía dentro del texto.
        ->and($origen->calle_altura)->toBe('San Luis 312')
        ->and($origen->depto)->toBe('3B')
        ->and($origen->comoTexto())->toBe('San Luis 312 3B, Yerba Buena');
});

test('the coordinates come back as floats and not as strings', function () {
    $parada = ParadaPedido::factory()->conElPunto()->create([
        'lat' => -26.8255341,
        'lon' => -65.2237405,
    ]);

    // `double precision` en la base: si alguna vez se convierte en decimal, esto vuelve string
    // y cualquier cuenta sobre la coordenada cambia de resultado sin avisar.
    expect($parada->fresh()->lat)->toBeFloat()
        ->and($parada->fresh()->lat)->toBe(-26.8255341)
        ->and($parada->fresh()->lon)->toBeFloat();
});

test('a coordinate outside the planet is refused by the table', function () {
    foreach ([['lat' => 91], ['lon' => -181]] as $cambio) {
        expect(fn () => DB::transaction(
            fn () => ParadaPedido::factory()->conElPunto()->create($cambio)
        ))->toThrow(QueryException::class);
    }
});

test('the route comes out in order, and the destination is the last stop', function () {
    // Cuatro puntos: es lo que todavía no existe como función, pero el modelo ya lo sostiene y
    // por eso el recorrido es una tabla y no dos pares de columnas.
    $pedido = Pedido::factory()->conElRecorrido(4)->create();

    expect($pedido->paradas->pluck('orden')->all())->toBe([1, 2, 3, 4])
        ->and($pedido->origen()->orden)->toBe(1)
        ->and($pedido->destino()->orden)->toBe(4);
});

test('a stop cannot be written twice in the same position', function () {
    $pedido = Pedido::factory()->create();

    expect(fn () => ParadaPedido::factory()->count(2)->create([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
    ]))->toThrow(QueryException::class);
});

test('writing an end again moves its stop instead of adding another', function () {
    $pedido = Pedido::factory()->create();

    $pedido->ponerLaParada(ParadaPedido::ORDEN_DEL_ORIGEN, 'San Luis 312', null, 'Yerba Buena', null);
    $pedido->ponerLaParada(ParadaPedido::ORDEN_DEL_ORIGEN, 'Muñecas 500', null, 'Tafí Viejo', null);

    // Es `updateOrCreate` sobre `(pedido_id, orden)`, que es único: un reintento del alta no
    // deja el recorrido con dos orígenes.
    expect($pedido->paradas)->toHaveCount(1)
        ->and($pedido->origen()->calle_altura)->toBe('Muñecas 500');
});

test('an order that only got its destination resolved does not claim an origin', function () {
    // Pasa de verdad en la API de integración: Google resuelve un extremo y no el otro. La
    // única parada del pedido es la 2, y leer «la más alta» como destino estaría bien, pero
    // leer «la más alta» como ORIGEN diría que sale y llega al mismo lugar.
    $pedido = Pedido::factory()->create();

    ParadaPedido::factory()->deLaApiDeIntegracion()->create([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_DESTINO,
    ]);

    expect($pedido->origen())->toBeNull()
        ->and($pedido->destino())->not->toBeNull()
        ->and($pedido->destino()->orden)->toBe(ParadaPedido::ORDEN_DEL_DESTINO);
});

test('an order that only got its origin resolved has no destination either', function () {
    $pedido = Pedido::factory()->create();

    ParadaPedido::factory()->deLaApiDeIntegracion()->create([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
    ]);

    // Y acá está el otro lado: la parada más alta ES el origen, así que `destino()` tiene que
    // decir que no hay, no devolver el origen.
    expect($pedido->origen())->not->toBeNull()
        ->and($pedido->destino())->toBeNull();
});
