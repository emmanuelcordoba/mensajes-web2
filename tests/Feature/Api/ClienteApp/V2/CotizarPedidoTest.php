<?php

use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
| Cuánto sale el envío, y de qué está hecho ese precio.
|
| ⚠️ El desglose existe para que la app pueda decir «el retorno suma $630» AL LADO del
| interruptor, en vez de dejar que se elija a ciegas y mostrar el total dos pantallas después.
| Lo que estos tests fijan es que el número que viaja sea el de esta tarifa y que las partes
| cierren con el total: si alguna vez no cierran, el cliente ve un precio y se le cobra otro.
|
| La aritmética en sí es de `CotizadorTest`, que la compara contra el sistema viejo. Acá se
| prueba el endpoint.
*/

/** Las mismas configuraciones de producción que usa `CotizadorTest`, medidas el 2026-10-06. */
function laTarifaParaCotizar(): void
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

    // El cartel que la oficina edita. Va acá porque el endpoint lo devuelve junto al precio y
    // `Configuracion::valor()` frena si la clave no existe.
    Configuracion::query()->updateOrCreate(
        ['nombre' => 'TIEMPO_DE_DEMORA'],
        ['titulo' => 'Tiempo de demora', 'tipo' => Configuracion::TIPO_TEXTO, 'valor' => '30 a 45 minutos'],
    );
}

function unClienteQueCotiza(): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => 'cotiza@example.test',
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create([
        'user_id' => $cuenta->id,
        'plataforma' => Cliente::PLATAFORMA_APP,
    ]);
}

/** @param  array<string, string|int>  $parametros */
function cotizando(Cliente $cliente, array $parametros): TestResponse
{
    return test()
        ->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?'.http_build_query($parametros));
}

beforeEach(function () {
    laTarifaParaCotizar();
});

test('the price comes with the breakdown of what it is made of', function () {
    $cliente = unClienteQueCotiza();

    // Siete kilómetros con retorno y cincuenta mil de garantía: el viaje «todo junto» de
    // `CotizadorTest`, que contra el sistema viejo da 8.080.
    cotizando($cliente, ['distancia' => 7000, 'retorno_origen' => 1, 'envia_dinero_monto' => 50000])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('costo', '8080')
        ->assertJsonPath('desglose.base', '7000')
        ->assertJsonPath('desglose.retorno', '630')
        ->assertJsonPath('desglose.garantia', '450');
});

test('the return is priced even when it was not asked for', function () {
    $cliente = unClienteQueCotiza();

    // ⚠️ Es el punto del campo: la app lo muestra ANTES de que lo prendan, que es el único
    // momento en el que saber cuánto suma sirve para algo.
    cotizando($cliente, ['distancia' => 7000, 'retorno_origen' => 0])
        ->assertOk()
        ->assertJsonPath('costo', '7000')
        ->assertJsonPath('desglose.retorno', '630');
});

test('the percentage of the return changes past five kilometres', function () {
    $cliente = unClienteQueCotiza();

    // 5% sobre 3.600 contra 9% sobre 5.000: por eso el número no se puede calcular en el
    // teléfono con una constante.
    cotizando($cliente, ['distancia' => 4999, 'retorno_origen' => 0])
        ->assertJsonPath('desglose.retorno', '180');

    cotizando($cliente, ['distancia' => 5000, 'retorno_origen' => 0])
        ->assertJsonPath('desglose.retorno', '450');
});

test('a guarantee of exactly one thousand adds nothing', function () {
    $cliente = unClienteQueCotiza();

    cotizando($cliente, ['distancia' => 0, 'retorno_origen' => 0, 'envia_dinero_monto' => 1000])
        ->assertJsonPath('costo', '3000')
        ->assertJsonPath('desglose.garantia', '0');

    // Un peso más ya es un paso entero.
    cotizando($cliente, ['distancia' => 0, 'retorno_origen' => 0, 'envia_dinero_monto' => 1001])
        ->assertJsonPath('desglose.garantia', '9');
});

test('the three parts add up to the price that is charged', function () {
    $cliente = unClienteQueCotiza();

    // ⚠️ La invariante que importa: si esto no cierra, la pantalla muestra un desglose que no
    // da el total que se cobra, y eso es un reclamo.
    foreach ([
        [7000, 1, 50000],
        [7000, 0, 50000],
        [4999, 1, null],
        [0, 0, null],
        [12500, 1, 1999],
    ] as [$metros, $retorno, $garantia]) {
        $cuerpo = cotizando($cliente, array_filter([
            'distancia' => $metros,
            'retorno_origen' => $retorno,
            'envia_dinero_monto' => $garantia,
        ], fn ($valor) => $valor !== null))->assertOk()->json();

        $suma = bcadd($cuerpo['desglose']['base'], $retorno ? $cuerpo['desglose']['retorno'] : '0', 2);
        $suma = bcadd($suma, $cuerpo['desglose']['garantia'], 2);

        expect(rtrim(rtrim($suma, '0'), '.'))->toBe($cuerpo['costo']);
    }
});

test('it takes a logged in client', function () {
    $this->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=7000&retorno_origen=0')
        ->assertUnauthorized();
});
