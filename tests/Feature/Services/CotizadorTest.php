<?php

use App\Models\Configuracion;
use App\Services\Cotizador;
use App\Support\Monto;

/*
| La tarifa.
|
| Los números esperados NO están inventados: salen de correr la fórmula del sistema viejo
| —`App\Pedido::cotizar()`, en coma flotante— con las seis configuraciones que tiene
| producción hoy. Si alguno cambia, cambió la tarifa, y eso es plata.
*/

/** Las configuraciones de producción, medidas el 2026-10-06. */
function laTarifaDeProduccion(): void
{
    foreach ([
        'COSTO_MINIMO' => '3000',
        'COSTO_POR_KM' => '900',
        'COSTO_POR_KM_5KM' => '1000',
        'COSTO_RETORNO' => '5',
        'COSTO_RETORNO_5KM' => '9',
        'COSTO_GARANTIA' => '9',
    ] as $nombre => $valor) {
        Configuracion::query()->updateOrCreate(
            ['nombre' => $nombre],
            ['titulo' => $nombre, 'tipo' => Configuracion::TIPO_NUMERO, 'valor' => $valor],
        );
    }
}

beforeEach(function () {
    laTarifaDeProduccion();
});

dataset('viajes', [
    // [metros, retorno, garantía, lo que cobra el sistema viejo]
    'menos de un kilómetro queda en el mínimo' => [0, false, null, '3000.00'],
    '999 metros son cero kilómetros' => [999, false, null, '3000.00'],
    'un kilómetro no llega al mínimo' => [1000, false, null, '3000.00'],
    'tres kilómetros tampoco' => [3000, false, null, '3000.00'],
    'cuatro kilómetros ya lo pasan' => [4999, false, null, '3600.00'],
    'a los cinco rige la tarifa larga' => [5000, false, null, '5000.00'],
    'siete kilómetros' => [7000, false, null, '7000.00'],
    'los metros de más no se cobran' => [12500, false, null, '12000.00'],
    'el retorno se suma sobre el mínimo' => [3000, true, null, '3150.00'],
    'el retorno corto es del 5%' => [4999, true, null, '3780.00'],
    'el retorno largo es del 9%' => [5000, true, null, '5450.00'],
    'retorno largo sobre siete kilómetros' => [7000, true, null, '7630.00'],
    'mil de garantía no suman' => [0, false, '1000', '3000.00'],
    'un peso más ya suma un paso' => [0, false, '1001', '3009.00'],
    'mil novecientos sigue siendo un paso' => [0, false, '1999', '3009.00'],
    'dos mil son dos pasos' => [0, false, '2000', '3018.00'],
    'cincuenta mil son cincuenta pasos' => [0, false, '50000', '3450.00'],
    'todo junto' => [7000, true, '50000', '8080.00'],
]);

test('cobra lo mismo que el sistema viejo', function (int $metros, bool $retorno, ?string $garantia, string $esperado) {
    expect((new Cotizador)->cotizar($metros, $retorno, $garantia))->toBe($esperado);
})->with('viajes');

test('un metro separa las dos tarifas, y es un salto de 1.400 pesos', function () {
    // ⚠️ No es un defecto que se arregle acá: es la tarifa que cobra la empresa, y está
    // escrita así desde siempre. Queda fijada para que nadie la "redondee" sin darse cuenta
    // de que el salto existe.
    $cotizador = new Cotizador;

    expect($cotizador->cotizar(4999))->toBe('3600.00')
        ->and($cotizador->cotizar(5000))->toBe('5000.00');
});

test('los kilómetros se truncan y no se redondean', function () {
    $cotizador = new Cotizador;

    // 5.999 metros son 5 kilómetros, no 6: el sistema viejo hace floor().
    expect($cotizador->cotizar(5999))->toBe('5000.00')
        ->and($cotizador->cotizar(6000))->toBe('6000.00');
});

test('una garantía vacía o no numérica no suma nada', function () {
    $cotizador = new Cotizador;

    expect($cotizador->cotizar(7000, false, null))->toBe('7000.00')
        ->and($cotizador->cotizar(7000, false, ''))->toBe('7000.00')
        ->and($cotizador->cotizar(7000, false, 'cualquier cosa'))->toBe('7000.00');
});

test('una distancia negativa no descuenta plata', function () {
    // No llega de Google, pero la ruta recibe un número de afuera. Sin el max(0) de por
    // medio, los kilómetros negativos restaban del mínimo.
    expect((new Cotizador)->cotizar(-5000))->toBe('3000.00');
});

test('dice qué configuración falta en vez de cotizar cualquier cosa', function () {
    // ⚠️ En el sistema viejo una clave ausente daba «Attempt to read property on null» en
    // medio de la cuenta, y en el peor caso cotizaba 0.
    Configuracion::query()->where('nombre', 'COSTO_POR_KM')->delete();

    expect(fn () => (new Cotizador)->cotizar(3000))
        ->toThrow(RuntimeException::class, 'COSTO_POR_KM');
});

test('la garantía sólo pide su costo cuando de verdad suma', function () {
    // Sin COSTO_GARANTIA cargado, un viaje sin garantía tiene que poder cotizarse igual:
    // es la configuración que menos se toca y no tiene por qué frenar al resto.
    Configuracion::query()->where('nombre', 'COSTO_GARANTIA')->delete();

    expect((new Cotizador)->cotizar(7000))->toBe('7000.00');

    expect(fn () => (new Cotizador)->cotizar(7000, false, '5000'))
        ->toThrow(RuntimeException::class, 'COSTO_GARANTIA');
});

test('las cuentas no pasan por punto flotante', function () {
    // Con un costo por kilómetro de muchos decimales, la cuenta vieja arrastra el error de
    // la coma flotante y ésta no. 7 × 1000.005 = 7000.035, que la columna guarda 7000.04.
    Configuracion::query()->where('nombre', 'COSTO_POR_KM_5KM')
        ->update(['valor' => '1000.005']);

    expect((new Cotizador)->cotizar(7000))->toBe('7000.04');
});

// ------------------------------------------------- hasta cuánta plata se acepta

/*
| El techo de la garantía.
|
| ⚠️ **No es el de la columna.** La garantía entra en `pedidos.garantia` pero además SUMA al
| precio, así que una garantía que entra en su columna puede producir un `pedidos.valor` que
| no: ahí estaba el 500. Con los valores de producción el techo acaba siendo el de la columna
| y no recorta nada; lo que estas pruebas fijan es que recorte solo cuando la tarifa se
| vuelve cara, y que el número cumpla su propiedad y no que sea tal número.
*/

test('con la tarifa de producción el techo es el de la columna', function () {
    expect(Cotizador::garantiaMaxima())->toBe(Monto::maximo());
});

test('y con un adicional caro el techo baja hasta que el precio entra en la columna', function () {
    // Un adicional desproporcionado: 2.000 por cada mil de garantía cobra el doble de lo que
    // el cadete lleva, así que la garantía no puede pasar de la mitad de la columna.
    Configuracion::query()->where('nombre', 'COSTO_GARANTIA')->update(['valor' => '2000']);

    $tope = Cotizador::garantiaMaxima();

    expect(bccomp($tope, Monto::maximo(), 2))->toBe(-1);

    // ⚠️ Y acá está lo que de verdad importa: el precio de un viaje con el tope justo todavía
    // entra en la columna. Es la propiedad que el número tiene que cumplir.
    expect(bccomp((new Cotizador)->cotizar(3000, true, $tope), Monto::maximo(), 2))
        ->toBeLessThanOrEqual(0);
});

test('y un mil más que el techo ya se sale', function () {
    // El techo es el ÚLTIMO que entra, no el primero que no: si fuera de más, el 500 vuelve.
    // La tarifa cuenta miles ENTEROS, así que el techo cae en el último centavo de su mil y
    // para que el precio cambie hay que pasar al mil siguiente.
    Configuracion::query()->where('nombre', 'COSTO_GARANTIA')->update(['valor' => '2000']);

    $unMilMas = bcadd(Cotizador::garantiaMaxima(), '0.01', 2);

    expect(bccomp((new Cotizador)->cotizar(3000, true, $unMilMas), Monto::maximo(), 2))->toBe(1);
});

test('sin COSTO_GARANTIA el techo es el de la columna y no explota', function () {
    /*
    | ⚠️ Esto corre en la VALIDACIÓN de cada petición. El resto del `Cotizador` frena a
    | propósito cuando falta una clave, pero tirar acá convertiría una configuración ausente
    | en un 500 para todo el que pida algo, incluso sin mandar un peso. El cálculo sigue
    | frenando igual —lo fija la prueba de más arriba—, así que nada queda tapado.
    */
    Configuracion::query()->where('nombre', 'COSTO_GARANTIA')->delete();

    expect(Cotizador::garantiaMaxima())->toBe(Monto::maximo());
});

test('y sin COSTO_MINIMO tampoco', function () {
    Configuracion::query()->where('nombre', 'COSTO_MINIMO')->delete();

    expect(Cotizador::garantiaMaxima())->toBe(Monto::maximo());
});

test('un adicional de cero no acota nada', function () {
    Configuracion::query()->where('nombre', 'COSTO_GARANTIA')->update(['valor' => '0']);

    expect(Cotizador::garantiaMaxima())->toBe(Monto::maximo());
});

/*
| El desglose: de qué está hecho ese precio.
|
| Existe para que la app pueda poner «suma $630» al lado del interruptor del retorno. Lo que
| hace falta fijar no es la aritmética —ya está arriba— sino que las partes CIERREN con el
| total, porque un desglose que no suma el precio que se cobra es un reclamo.
*/

test('las tres partes suman exacto el total, en los veinte viajes', function (int $metros, bool $retorno, ?string $garantia, string $esperado) {
    $desglose = (new Cotizador)->desglose($metros, $retorno, $garantia);

    // El retorno se informa siempre, pero sólo suma si se pidió.
    $suma = bcadd($desglose['base'], $retorno ? $desglose['retorno'] : '0', 2);

    expect(bcadd($suma, $desglose['garantia'], 2))->toBe($esperado);
})->with('viajes');

test('el retorno se cotiza aunque no se haya pedido', function () {
    // ⚠️ Es el punto del campo: la app muestra cuánto costaría ANTES de que lo prendan.
    $cotizador = new Cotizador;

    expect($cotizador->desglose(7000, false)['retorno'])->toBe('630.00')
        ->and($cotizador->desglose(7000, true)['retorno'])->toBe('630.00');
});

test('el porcentaje del retorno cambia a los cinco kilómetros', function () {
    // 5% sobre 3.600 contra 9% sobre 5.000. Por esto el número no puede ser una constante
    // en el teléfono.
    $cotizador = new Cotizador;

    expect($cotizador->desglose(4999)['retorno'])->toBe('180.00')
        ->and($cotizador->desglose(5000)['retorno'])->toBe('450.00');
});

test('la garantía vale lo mismo con retorno y sin retorno', function () {
    // La garantía se suma al final, después del porcentaje: no se multiplica por el retorno.
    $cotizador = new Cotizador;

    expect($cotizador->desglose(7000, false, '50000')['garantia'])->toBe('450.00')
        ->and($cotizador->desglose(7000, true, '50000')['garantia'])->toBe('450.00');
});

test('sin garantía la garantía no suma nada', function () {
    expect((new Cotizador)->desglose(7000, true)['garantia'])->toBe('0.00');
});
