<?php

use App\Support\Monto;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
| Cuánta plata entra en una columna de dinero.
|
| ⚠️ Lo que estos tests fijan no es la aritmética —es una cadena de nueves— sino las dos
| cosas que hacen que el tope sirva: que sea EXACTAMENTE el de la columna, comprobado contra
| PostgreSQL, y que una columna que cambie de forma rompa una prueba y no un pedido en
| producción. Ver `App\Support\Monto`.
*/

// ------------------------------------------------------- el tope contra la base

test('el máximo es el último valor que PostgreSQL acepta en la columna', function () {
    // ⚠️ Se comprueba con un cast y no con un insert a propósito: lo que se está fijando es
    // la forma `numeric(12,2)`, no las veinte columnas que hacen falta para un pedido.
    $tipo = 'numeric('.Monto::DIGITOS.','.Monto::DECIMALES.')';

    $entra = DB::selectOne('select cast(? as '.$tipo.') as valor', [Monto::maximo()]);

    expect($entra->valor)->toBe(Monto::maximo());
});

test('y un centavo más no entra', function () {
    $tipo = 'numeric('.Monto::DIGITOS.','.Monto::DECIMALES.')';
    $unCentavoMas = bcadd(Monto::maximo(), '0.01', 2);

    expect(fn () => DB::transaction(
        fn () => DB::selectOne('select cast(? as '.$tipo.') as valor', [$unCentavoMas])
    ))->toThrow(QueryException::class);
});

test('ni un valor que redondea hacia arriba', function () {
    /*
    | ⚠️ **PostgreSQL redondea ANTES de comprobar el rango.** El error no es «mayor que el
    | máximo» sino «must round to an absolute value less than 10^10», así que
    | `9999999999.999` —que tiene los mismos diez dígitos enteros— también revienta. Por eso
    | el tope se compara sobre el valor numérico completo y no sobre los dígitos enteros.
    */
    $tipo = 'numeric('.Monto::DIGITOS.','.Monto::DECIMALES.')';

    expect(fn () => DB::transaction(
        fn () => DB::selectOne('select cast(? as '.$tipo.') as valor', ['9999999999.999'])
    ))->toThrow(QueryException::class);
});

// --------------------------------------------- que la columna no se vaya sola

test('cada columna de dinero tiene la forma que esto dice que tiene', function (string $ruta) {
    /*
    | ⚠️ **Es la prueba que mantiene honesto al tope.** `Monto` escribe la forma de la
    | columna y deriva el valor; si alguien agranda `pedidos.valor` con una migración y no
    | toca `Monto`, la validación sigue rechazando montos que la columna ya aceptaría —y, al
    | revés, si la achica, vuelve el 500. Esto lo dice acá y no en producción.
    */
    [$tabla, $columna] = explode('.', $ruta);

    $forma = DB::selectOne(
        'select numeric_precision, numeric_scale
         from information_schema.columns
         where table_schema = current_schema() and table_name = ? and column_name = ?',
        [$tabla, $columna],
    );

    expect($forma)->not->toBeNull()
        ->and((int) $forma->numeric_precision)->toBe(Monto::DIGITOS)
        ->and((int) $forma->numeric_scale)->toBe(Monto::DECIMALES);
})->with(Monto::COLUMNAS);

test('y no quedó ninguna columna de dinero afuera de la lista', function () {
    /*
    | ⚠️ La otra mitad de la prueba de arriba: ésa comprueba las columnas que `Monto` nombra,
    | y ésta que no haya ninguna más. Una columna `numeric` nueva que nadie agregue a la
    | lista se validaría contra un tope que no es el suyo, y nadie se enteraría.
    */
    $enElEsquema = collect(DB::select(
        "select table_name, column_name
         from information_schema.columns
         where table_schema = current_schema() and data_type = 'numeric'"
    ))->map(fn (object $fila): string => $fila->table_name.'.'.$fila->column_name)
        ->sort()
        ->values()
        ->all();

    expect($enElEsquema)->toBe(collect(Monto::COLUMNAS)->sort()->values()->all());
});

test('el máximo entero no tiene centavos, para los campos que no los aceptan', function () {
    expect(Monto::maximoEntero())->toBe(9999999999)
        ->and(bccomp((string) Monto::maximoEntero(), Monto::maximo(), 2))->toBe(-1);
});

// ------------------------------------------------------- cómo se lee el número

test('el monto se escribe como lo lee una persona', function (string $monto, string $texto) {
    expect(Monto::comoTexto($monto))->toBe($texto);
})->with([
    ['9999999999.99', '9.999.999.999,99'],
    ['3000', '3.000,00'],
    ['3000.5', '3.000,50'],
    ['999', '999,00'],
    ['1000', '1.000,00'],
    ['0', '0,00'],
    ['-1500.25', '-1.500,25'],
]);

test('y no pasa por un float, que a doce dígitos ya miente', function () {
    // ⚠️ `number_format((float) '9999999999.99', 2, ',', '.')` es la manera obvia de escribir
    // esto, y el mensaje de error diría un número distinto del que la validación compara.
    expect(Monto::comoTexto(Monto::maximo()))
        ->toBe('9.999.999.999,99')
        ->toContain(',99');
});
