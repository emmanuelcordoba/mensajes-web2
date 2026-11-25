<?php

use App\Models\Cliente;
use App\Models\DireccionCliente;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Las direcciones que el cliente se guarda para no volver a tipearlas.
|
| Lo que se fija acá es que la tabla no pueda guardar una dirección a medias: sin
| coordenadas, sin place_id o repetida. Es la decisión de fondo de esta tabla —acá sólo
| entran direcciones verificadas— y si se puede evadir, la app queda ofreciéndole al
| cliente direcciones con las que no va a poder pedir.
*/

test('an address belongs to its client and reads back as one line', function () {
    $cliente = Cliente::factory()->create();

    $direccion = $cliente->direcciones()->create([
        'etiqueta' => 'Local',
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'San Miguel de Tucumán',
        'provincia' => 'Tucumán',
        'lat' => -26.8255,
        'lon' => -65.2237,
        'place_id' => 'ChIJ0000000000000001',
    ]);

    // El mismo formato que guarda el pedido, porque sale de la misma función: es lo que se
    // copia a `clientes.direccion`, que es la que después lee el panel.
    expect($direccion->comoTexto())->toBe('San Luis 312 3B, San Miguel de Tucumán')
        ->and($direccion->cliente->is($cliente))->toBeTrue()
        ->and($direccion->principal)->toBeFalse();
});

test('an address with no apartment has no spare space before the comma', function () {
    $direccion = DireccionCliente::factory()->make([
        'calle_altura' => 'Muñecas 1500',
        'depto' => null,
        'localidad' => 'Yerba Buena',
    ]);

    expect($direccion->comoTexto())->toBe('Muñecas 1500, Yerba Buena');
});

test('coordinates and place id come back as what they are', function () {
    $direccion = DireccionCliente::factory()->create([
        'lat' => -26.8255341,
        'lon' => -65.2237405,
    ]);

    // `double` en la base: si alguna vez se convierte en decimal, esto vuelve string y
    // cualquier cuenta sobre la coordenada cambia de resultado sin avisar.
    expect($direccion->fresh()->lat)->toBeFloat()
        ->and($direccion->fresh()->lon)->toBeFloat()
        ->and($direccion->fresh()->lat)->toBe(-26.8255341);
});

test('a client has one main address, and it is the one offered first', function () {
    $cliente = Cliente::factory()->create();

    DireccionCliente::factory()->for($cliente)->create(['etiqueta' => 'Depósito']);
    $principal = DireccionCliente::factory()->for($cliente)->principal()->create(['etiqueta' => 'Local']);

    expect($cliente->direccionPrincipal->is($principal))->toBeTrue()
        ->and($cliente->direcciones->first()->is($principal))->toBeTrue()
        ->and($cliente->direcciones)->toHaveCount(2);
});

test('the database refuses a second main address for the same client', function () {
    $cliente = Cliente::factory()->create();
    DireccionCliente::factory()->for($cliente)->principal()->create();

    // El índice parcial `direcciones_una_principal_por_cliente`. Se prueba contra la base y
    // no contra el modelo porque es ahí donde tiene que sostenerse: cambiar la principal son
    // dos escrituras, y entre una y otra el estado inválido no puede quedar guardado.
    expect(fn () => DB::transaction(
        fn () => DireccionCliente::factory()->for($cliente)->principal()->create()
    ))->toThrow(QueryException::class, 'direcciones_una_principal_por_cliente');

    // Otro cliente sí puede tener la suya.
    expect(DireccionCliente::factory()->principal()->create()->principal)->toBeTrue();
});

test('deleting the main address lets another one take its place', function () {
    $cliente = Cliente::factory()->create();
    $vieja = DireccionCliente::factory()->for($cliente)->principal()->create();

    $vieja->delete();

    // El índice es parcial sobre `deleted_at IS NULL`: una principal borrada no puede dejar
    // al cliente sin poder nombrar otra.
    $nueva = DireccionCliente::factory()->for($cliente)->principal()->create();

    expect($nueva->principal)->toBeTrue()
        ->and($cliente->refresh()->direccionPrincipal->is($nueva))->toBeTrue();
});

test('the same address cannot be saved twice by the same client', function () {
    $cliente = Cliente::factory()->create();
    $guardada = DireccionCliente::factory()->for($cliente)->create(['depto' => null]);

    expect(fn () => DB::transaction(fn () => DireccionCliente::factory()->for($cliente)->create([
        'place_id' => $guardada->place_id,
        'depto' => null,
    ])))->toThrow(QueryException::class, 'direcciones_sin_repetir_por_cliente');

    // ⚠️ Pero dos oficinas de la misma torre comparten el `place_id` de Google y son dos
    // direcciones distintas para el cliente: el depto entra en la clave justamente por esto.
    $otraOficina = DireccionCliente::factory()->for($cliente)->create([
        'place_id' => $guardada->place_id,
        'depto' => '5C',
    ]);

    expect($otraOficina->exists)->toBeTrue();

    // Y el mismo lugar guardado por otro cliente tampoco choca.
    expect(DireccionCliente::factory()->create(['place_id' => $guardada->place_id])->exists)->toBeTrue();
});

test('an address without coordinates or place id does not get in', function () {
    $cliente = Cliente::factory()->create();

    $fila = fn (array $cambios): array => array_merge([
        'cliente_id' => $cliente->id,
        'calle_altura' => 'San Martín 100',
        'localidad' => 'Alderetes',
        'provincia' => 'Tucumán',
        'lat' => -26.81,
        'lon' => -65.12,
        'place_id' => 'ChIJ'.fake()->bothify('??##??##'),
    ], $cambios);

    // Ésta es la decisión de la tabla, y por eso se prueba escribiendo directo: una dirección
    // sin coordenadas no sirve para cotizar ni rutear, y la app no tendría cómo distinguirla
    // de una buena. Si esto pasa, la migración dejó de impedir el backfill que no queremos.
    foreach (['lat' => null, 'lon' => null, 'place_id' => null, 'localidad' => null, 'provincia' => null] as $columna => $valor) {
        expect(fn () => DB::transaction(
            fn () => DB::table('direcciones_clientes')->insert($fila([$columna => $valor]))
        ))->toThrow(QueryException::class, 'SQLSTATE[23502]');
    }

    // Y un texto en blanco tampoco, que es la forma de esquivar un NOT NULL.
    foreach (['calle_altura', 'localidad', 'provincia', 'place_id'] as $columna) {
        expect(fn () => DB::transaction(
            fn () => DB::table('direcciones_clientes')->insert($fila([$columna => '   ']))
        ))->toThrow(QueryException::class, "direcciones_clientes_{$columna}_check");
    }
});

test('a coordinate outside the planet is refused', function () {
    $cliente = Cliente::factory()->create();

    foreach ([['lat' => 91], ['lat' => -91], ['lon' => 181], ['lon' => -181]] as $cambio) {
        expect(fn () => DB::transaction(fn () => DB::table('direcciones_clientes')->insert(array_merge([
            'cliente_id' => $cliente->id,
            'calle_altura' => 'San Martín 100',
            'localidad' => 'Alderetes',
            'provincia' => 'Tucumán',
            'lat' => -26.81,
            'lon' => -65.12,
            'place_id' => 'ChIJ'.fake()->bothify('??##??##'),
        ], $cambio))))->toThrow(QueryException::class, 'direcciones_clientes_l');
    }
});

test('coverage is asked again when reading, with the same criterion as the rest', function () {
    // La cobertura es configuración y puede cambiar después de que el cliente guardó: una
    // dirección de hace seis meses puede haber quedado afuera sin que nadie la toque.
    expect(DireccionCliente::factory()->make()->estaEnCobertura())->toBeTrue()
        ->and(DireccionCliente::factory()->fueraDeCobertura()->make()->estaEnCobertura())->toBeFalse();

    // Provincia Y localidad, que es el criterio de `Ubicacion`: con la localidad sola, una
    // Yerba Buena de otra provincia pasaría.
    expect(DireccionCliente::factory()->make(['provincia' => 'Salta'])->estaEnCobertura())->toBeFalse();

    // Y compara normalizado, así una tilde o una mayúscula no dejan una dirección afuera.
    expect(DireccionCliente::factory()->make([
        'localidad' => 'TAFI VIEJO',
        'provincia' => 'tucuman',
    ])->estaEnCobertura())->toBeTrue();
});

test('an address knows how to name itself to Directions', function () {
    $direccion = DireccionCliente::factory()->make(['place_id' => 'ChIJ0000000000000002']);

    // Se prefiere el `place_id` sobre las coordenadas: un place_id de un comercio conoce su
    // acceso, y un par de coordenadas se engancha a la calle más cercana. La misma dirección
    // puede cotizar distinto según cómo se la pida.
    expect($direccion->comoUbicacion()->comoParametro())->toBe('place_id:ChIJ0000000000000002');
});

test('an address cannot be hung on another client through mass assignment', function () {
    $cliente = Cliente::factory()->create();
    $ajeno = Cliente::factory()->create();

    $direccion = $cliente->direcciones()->create(
        DireccionCliente::factory()->raw(['cliente_id' => $ajeno->id])
    );

    // `cliente_id` queda afuera de Fillable a propósito: una dirección se crea desde su
    // cliente, así que un cuerpo de petición no puede colgarla de otro.
    expect($direccion->cliente_id)->toBe($cliente->id);
});
