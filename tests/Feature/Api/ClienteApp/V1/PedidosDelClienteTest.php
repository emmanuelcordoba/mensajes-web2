<?php

use App\Models\Cadete;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\LogEstadoPedido;
use App\Models\ParadaPedido;
use App\Models\Pedido;
use App\Models\Rol;
use App\Models\User;
use App\Models\UserFoto;
use App\Services\Cotizador;
use App\Services\FotosDePerfil;
use App\Services\PedidoDelClienteApp;
use App\Support\Monto;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/*
| Los pedidos de un cliente de la app: mirarlos, aceptar la cotización, cancelar, y cargar uno
| nuevo con su cotización.
|
| ⚠️ **Las dos escrituras del cliente son condicionadas**, por lo mismo que las del cadete: un
| teléfono repite. Y antes no miraban el estado: `destroy()` borraba el pedido En curso —con
| el cadete en la calle— y `aceptar()` lo movía desde cualquier estado, así que uno ya
| entregado volvía atrás. Es API-3, y la mitad de estos tests es eso.
*/

function unClienteConPedidos(array $extra = [], string $email = 'pedidos@example.test'): Cliente
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CLIENTE_APP], ['display_rol' => 'Cliente app']);

    $cuenta = User::factory()->create([
        'rol_id' => $rol->id,
        'email' => $email,
        'email_verified_at' => now(),
    ]);

    return Cliente::factory()->create(array_merge([
        'user_id' => $cuenta->id,
        'nombres' => 'Ana',
        'apellidos' => 'Gómez',
        'telefono' => '3815551234',
        'plataforma' => Cliente::PLATAFORMA_APP,
    ], $extra));
}

function unPedidoDelCliente(Cliente $cliente, string $estado, array $extra = []): Pedido
{
    return Pedido::factory()->create(array_merge([
        'cliente_id' => $cliente->id,
        'cadete_id' => null,
        'estado' => $estado,
        'plataforma_origen' => Pedido::PLATAFORMA_APP,
        'direccion' => 'San Luis 312, San Miguel de Tucumán',
        'destino' => 'Muñecas 500, San Miguel de Tucumán',
        'valor' => '3000.00',
        'garantia' => null,
    ], $extra));
}

function laTarifaDeLaApp(): void
{
    $valores = [
        'COSTO_MINIMO' => '3000',
        'COSTO_POR_KM' => '500',
        'COSTO_TARIFA_LARGA' => '600',
        'COSTO_RETORNO' => '1000',
        'COSTO_GARANTIA' => '200',
        'COBRANZA_SALDO_PORCENTAJE' => '18',
        'TIEMPO_DE_DEMORA' => '30 a 45 minutos',
    ];

    foreach ($valores as $nombre => $valor) {
        Configuracion::query()->updateOrCreate(
            ['nombre' => $nombre],
            [
                'titulo' => $nombre,
                'tipo' => $nombre === 'TIEMPO_DE_DEMORA' ? Configuracion::TIPO_TEXTO : Configuracion::TIPO_NUMERO,
                'valor' => $valor,
            ],
        );
    }
}

/** El cuerpo que manda `modal-confirmar.component.ts` al cargar un pedido. */
function elFormularioDeAlta(array $cambios = []): array
{
    return array_merge([
        'direccion_origen_calle_altura' => 'San Luis 312',
        'direccion_origen_depto' => null,
        'direccion_origen_localidad' => 'San Miguel de Tucumán',
        'direccion_destino_calle_altura' => 'Muñecas 500',
        'direccion_destino_depto' => null,
        'direccion_destino_localidad' => 'San Miguel de Tucumán',
        'costo' => '3000',
        'tipo_paquete' => 'Caja',
        'peso_paquete' => 'Hasta 5 kg',
        'retorno_origen' => false,
        'envia_dinero_monto' => null,
        'valor_declarado' => null,
        'telefono' => '3815551234',
        'detalle' => 'Timbre 3',
    ], $cambios);
}

// -------------------------------------------------------------------- el listado

test('the list brings his own orders, the newest first', function () {
    $cliente = unClienteConPedidos();
    $otro = unClienteConPedidos(['telefono' => '3810000000'], 'otro@example.test');

    $viejo = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);
    $viejo->forceFill(['created_at' => Carbon::now()->subDays(3)])->save();

    $nuevo = unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);
    $nuevo->forceFill(['created_at' => Carbon::now()])->save();

    unPedidoDelCliente($otro, Pedido::ESTADO_COTIZADO);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue()
        ->and($respuesta->json('pedidos'))->toHaveCount(2)
        ->and($respuesta->json('pedidos.0._id'))->toBe((string) $nuevo->id)
        ->and($respuesta->json('pedidos.1._id'))->toBe((string) $viejo->id);
});

test('the order is by when it was ordered, not by when it was last touched', function () {
    $cliente = unClienteConPedidos();

    // ⚠️ Antes se ordenaba por `updated_at`, así que este pedido de hace tres días —que la
    // central movió recién— saltaba arriba del de ayer. El cliente espera «mis últimos
    // pedidos», no «lo último que alguien tocó».
    $viejoYMovido = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);
    $viejoYMovido->forceFill([
        'created_at' => Carbon::now()->subDays(3),
        'updated_at' => Carbon::now(),
    ])->save();

    $nuevoYQuieto = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);
    $nuevoYQuieto->forceFill([
        'created_at' => Carbon::now()->subDay(),
        'updated_at' => Carbon::now()->subDay(),
    ])->save();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    expect($respuesta->json('pedidos.0._id'))->toBe((string) $nuevoYQuieto->id)
        ->and($respuesta->json('pedidos.1._id'))->toBe((string) $viejoYMovido->id);
});

test('the list carries the fields the screen prints and not the one who loaded it', function () {
    $cliente = unClienteConPedidos();
    unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    // `listado.page.html` imprime numero, created_at, estado y valor.
    expect($respuesta->json('pedidos.0'))
        ->toHaveKeys(['_id', 'numero', 'estado', 'valor', 'created_at'])
        // ⚠️ Quién cargó el pedido: si lo cargó el panel es un empleado, con su email. La
        // app no lo lee. Ver SEC-14.
        ->and($respuesta->json('pedidos.0'))->not->toHaveKey('user')
        // Sin los dos ceros de atrás, como todo el dinero del proyecto.
        ->and($respuesta->json('pedidos.0.valor'))->toBe('3000');
});

test('the state travels as the word the screens compare against', function () {
    // ⚠️ `pedido.page.ts:32` y `listado.page.ts:46` hacen `=== 'Sin asignar'`, `=== 'En
    // curso'` y compañía. No es un código interno que se pueda renombrar.
    $cliente = unClienteConPedidos();
    unPedidoDelCliente($cliente, Pedido::ESTADO_EN_CURSO);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk()
        ->assertJsonPath('pedidos.0.estado', 'En curso');
});

// ------------------------------------------------------------------ la paginación

/*
| El listado devolvía TODOS los pedidos del cliente, siempre. Medido el 2026-11-26: el peor
| cliente tiene 19.387 —seis años— y su respuesta pesaba 5.121 KB, que viajaban en cada
| apertura de la pestaña y en cada pull-to-refresh. De esos 19.387, los accionables eran 2.
|
| ⚠️ Lo que estos tests cuidan sobre todo es que **sin parámetros siga contestando lo de
| antes**: la app que está en los teléfonos no manda ninguno.
*/

/** Varios pedidos del cliente, el primero de la lista el más viejo. */
function unosPedidos(Cliente $cliente, int $cuantos): array
{
    $pedidos = [];

    foreach (range(1, $cuantos) as $i) {
        $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);
        $pedido->forceFill(['created_at' => Carbon::now()->subMinutes($cuantos - $i)])->save();
        $pedidos[] = $pedido;
    }

    return $pedidos;
}

test('without parameters it answers the whole history, like the published app expects', function () {
    $cliente = unClienteConPedidos();
    unosPedidos($cliente, 7);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    expect($respuesta->json('pedidos'))->toHaveCount(7)
        // Y sin `hay_mas`, porque no hay páginas: pedirle otra no traería nada.
        ->and($respuesta->json('hay_mas'))->toBeFalse();
});

test('with a limit it answers one page, the newest first', function () {
    $cliente = unClienteConPedidos();
    $pedidos = unosPedidos($cliente, 7);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos?limite=3')
        ->assertOk();

    expect($respuesta->json('pedidos'))->toHaveCount(3)
        ->and($respuesta->json('pedidos.0._id'))->toBe((string) $pedidos[6]->id)
        ->and($respuesta->json('pedidos.2._id'))->toBe((string) $pedidos[4]->id)
        ->and($respuesta->json('hay_mas'))->toBeTrue()
        // El cursor de la próxima: el último que se llevó.
        ->and($respuesta->json('proximo'))->toBe($pedidos[4]->id);
});

test('the cursor walks the whole history without repeating or skipping one', function () {
    $cliente = unClienteConPedidos();
    $pedidos = unosPedidos($cliente, 10);

    $vistos = [];
    $cursor = null;

    // Se recorre entero de a tres, como lo haría el «Ver más» de la app.
    for ($pagina = 0; $pagina < 10; $pagina++) {
        $url = '/api/clientesapp/getpedidos?limite=3'.($cursor !== null ? '&antes_de='.$cursor : '');

        $respuesta = $this->actingAs($cliente->user, 'sanctum')->getJson($url)->assertOk();

        $ids = array_column($respuesta->json('pedidos'), '_id');

        if ($ids === []) {
            break;
        }

        $vistos = [...$vistos, ...$ids];
        $cursor = $respuesta->json('proximo');
    }

    // ⚠️ Ni repetidos ni faltantes: es lo que un `OFFSET` no garantiza cuando entran pedidos
    // nuevos mientras alguien avanza, y por eso esto es un cursor.
    expect($vistos)->toHaveCount(10)
        ->and(array_unique($vistos))->toHaveCount(10)
        ->and($vistos)->toBe(array_map(
            fn (Pedido $p): string => (string) $p->id,
            array_reverse($pedidos),
        ));
});

test('a new order while paging does not shift the pages', function () {
    $cliente = unClienteConPedidos();
    $pedidos = unosPedidos($cliente, 5);

    $primera = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos?limite=2')
        ->assertOk();

    // Entra uno nuevo entre una página y la otra, que es lo normal en esta pantalla.
    $recien = unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);
    $recien->forceFill(['created_at' => Carbon::now()->addMinute()])->save();

    $segunda = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos?limite=2&antes_de='.$primera->json('proximo'))
        ->assertOk();

    // Con OFFSET, el pedido nuevo correría todo un lugar y la segunda página repetiría el
    // último de la primera. Con el cursor, sigue donde quedó.
    expect(array_column($segunda->json('pedidos'), '_id'))->toBe([
        (string) $pedidos[2]->id,
        (string) $pedidos[1]->id,
    ]);
});

test('a cursor that is not his does not move anything', function () {
    $cliente = unClienteConPedidos();
    $otro = unClienteConPedidos(['telefono' => '3810000000'], 'ajeno@example.test');

    unosPedidos($cliente, 3);
    $ajeno = unPedidoDelCliente($otro, Pedido::ESTADO_FINALIZADO);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos?limite=5&antes_de='.$ajeno->id)
        ->assertOk();

    // ⚠️ No da error a propósito: contestar 404 o 422 por un id ajeno diría si ese pedido
    // existe, y los ids son correlativos. Se ignora y la página sale desde el principio.
    expect($respuesta->json('pedidos'))->toHaveCount(3);
});

test('the limit has a ceiling, so it cannot be used to ask for everything again', function () {
    $cliente = unClienteConPedidos();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos?limite=999999')
        ->assertStatus(422);

    expect($respuesta->json('error'))->toHaveKey('limite');
});

test('the safety cap keeps the worst case from answering everything', function () {
    $cliente = unClienteConPedidos();
    unosPedidos($cliente, PedidoDelClienteApp::TOPE_DEL_LISTADO + 5);

    // ⚠️ Es un cambio de comportamiento para los 22 clientes que pasan de mil pedidos, tomado
    // a conciencia: lo que pierden es historial que esa pantalla no permite recorrer igual, y
    // a cambio nadie manda 5 MB desde un teléfono que no podemos actualizar.
    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk();

    expect($respuesta->json('pedidos'))->toHaveCount(PedidoDelClienteApp::TOPE_DEL_LISTADO);
});

// ---------------------------------------------------------------------- el detalle

test('the detail brings the cadete only while the order is on the way', function () {
    Storage::fake(FotosDePerfil::disco());

    $cliente = unClienteConPedidos();

    $rolCadete = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);
    $cuentaDelCadete = User::factory()->create(['rol_id' => $rolCadete->id, 'email' => 'cad@example.test']);

    Storage::disk(FotosDePerfil::disco())->put(FotosDePerfil::CARPETA.'/c.jpg', 'bytes');
    UserFoto::query()->create([
        'user_id' => $cuentaDelCadete->id,
        'ruta_archivo' => FotosDePerfil::CARPETA.'/c.jpg',
    ]);

    $cadete = Cadete::factory()->create([
        'user_id' => $cuentaDelCadete->id,
        'numero_movil' => 77,
        'nombres' => 'Juan',
        'apellidos' => 'Pérez',
        'modalidad_cobranza' => Cadete::COBRANZA_SEMANAL,
    ]);

    $enCurso = unPedidoDelCliente($cliente, Pedido::ESTADO_EN_CURSO, ['cadete_id' => $cadete->id]);
    $asignado = unPedidoDelCliente($cliente, Pedido::ESTADO_ASIGNADO, ['cadete_id' => $cadete->id]);

    $conCadete = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$enCurso->id)
        ->assertOk();

    // `pedido.page.html:90-99` lee estos cuatro, y la foto va a un `<img [src]>`.
    expect($conCadete->json('pedido.cadete.nombres'))->toBe('Juan')
        ->and($conCadete->json('pedido.cadete.apellidos'))->toBe('Pérez')
        ->and($conCadete->json('pedido.cadete.numero_movil'))->toBe(77)
        ->and($conCadete->json('pedido.cadete.user.foto'))->toBeString()
        // ⚠️ El sistema viejo mandaba el cadete entero: DNI, teléfono, dirección, saldo,
        // deuda y el token de notificaciones. Ver SEC-14.
        ->and($conCadete->json('pedido.cadete'))->not->toHaveKey('dni')
        ->and($conCadete->json('pedido.cadete'))->not->toHaveKey('telefono')
        ->and($conCadete->json('pedido.cadete'))->not->toHaveKey('cobranza_saldo');

    // ⚠️ Mientras está asignado y sin confirmar, quién lo tiene no es asunto del cliente: la
    // pantalla sólo lo dibuja «En curso».
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$asignado->id)
        ->assertOk()
        ->assertJsonPath('pedido.cadete', null);
});

test('somebody else order answers 404 and not 403', function () {
    // ⚠️ El binding resuelve cualquier pedido por id sin mirar de quién es, y un 403
    // confirmaría que existe. Los ids son correlativos.
    $cliente = unClienteConPedidos();
    $otro = unClienteConPedidos(['telefono' => '3810000000'], 'otro@example.test');

    $ajeno = unPedidoDelCliente($otro, Pedido::ESTADO_COTIZADO);

    foreach ([
        ['getJson', '/api/clientesapp/pedidos/'.$ajeno->id],
        ['postJson', '/api/clientesapp/pedidos/'.$ajeno->id.'/aceptar'],
        ['deleteJson', '/api/clientesapp/pedidos/'.$ajeno->id],
    ] as [$metodo, $url]) {
        $this->actingAs($cliente->user, 'sanctum')
            ->{$metodo}($url)
            ->assertStatus(404)
            ->assertJsonPath('error', 'No se encontró el pedido solicitado.');
    }

    expect($ajeno->fresh())->not->toBeNull()
        ->and($ajeno->fresh()->estado)->toBe(Pedido::ESTADO_COTIZADO);
});

// ---------------------------------------------------------------------- aceptar

test('the client accepts the quote and the change is logged', function () {
    $cliente = unClienteConPedidos();
    $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/clientesapp/pedidos/'.$pedido->id.'/aceptar')
        ->assertOk()
        ->assertJsonPath('ok', true);

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ACEPTADO)
        ->and(LogEstadoPedido::query()->where('pedido_id', $pedido->id)->count())->toBe(1);
});

test('the second tap answers the same as the first', function () {
    // Desde «Aceptado» es el mismo paso repetido: el cliente ya había confirmado.
    $cliente = unClienteConPedidos();
    $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/clientesapp/pedidos/'.$pedido->id.'/aceptar')->assertOk();
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/clientesapp/pedidos/'.$pedido->id.'/aceptar')->assertOk();

    expect($pedido->fresh()->estado)->toBe(Pedido::ESTADO_ACEPTADO);
});

test('an order already on the way cannot be moved back to accepted', function () {
    // ⚠️ Es API-3: antes CUALQUIER estado pasaba a «Aceptado», así que un pedido En curso o
    // Finalizado volvía atrás.
    $cliente = unClienteConPedidos();

    foreach ([Pedido::ESTADO_EN_CURSO, Pedido::ESTADO_FINALIZADO, Pedido::ESTADO_SIN_ASIGNAR] as $estado) {
        $pedido = unPedidoDelCliente($cliente, $estado);

        $this->actingAs($cliente->user, 'sanctum')
            ->postJson('/api/clientesapp/pedidos/'.$pedido->id.'/aceptar')
            ->assertStatus(422)
            ->assertJsonPath('error', 'El pedido ya no se puede aceptar.');

        expect($pedido->fresh()->estado)->toBe($estado);
    }
});

// ---------------------------------------------------------------------- cancelar

test('the client cancels an order that has no cadete yet', function () {
    $cliente = unClienteConPedidos();

    foreach (PedidoDelClienteApp::SE_PUEDE_CANCELAR as $estado) {
        $pedido = unPedidoDelCliente($cliente, $estado);

        $this->actingAs($cliente->user, 'sanctum')
            ->deleteJson('/api/clientesapp/pedidos/'.$pedido->id)
            ->assertOk()
            ->assertJsonPath('ok', true);

        // Borrado lógico: desaparece del listado y la fila queda.
        expect(Pedido::query()->find($pedido->id))->toBeNull()
            ->and(Pedido::withTrashed()->find($pedido->id))->not->toBeNull();
    }
});

test('an order with a cadete can no longer be cancelled', function () {
    // ⚠️ Es API-3: antes se borraba en cualquier estado, En curso y Finalizado incluidos, o
    // sea con el cadete en la calle.
    $cliente = unClienteConPedidos();

    foreach ([Pedido::ESTADO_ASIGNADO, Pedido::ESTADO_EN_CURSO, Pedido::ESTADO_FINALIZADO] as $estado) {
        $pedido = unPedidoDelCliente($cliente, $estado);

        $this->actingAs($cliente->user, 'sanctum')
            ->deleteJson('/api/clientesapp/pedidos/'.$pedido->id)
            ->assertStatus(422)
            ->assertJsonPath('error', 'El pedido ya no se puede cancelar.');

        expect(Pedido::query()->find($pedido->id))->not->toBeNull();
    }
});

// ------------------------------------------------------------------- cotizar (v2)

test('the quote uses the same tariff as the counter', function () {
    // ⚠️ En el sistema viejo esto llama a `Pedido::cotizar()`, el mismo método que el panel,
    // pero nadie garantizaba que siguieran coincidiendo. Acá es el mismo `Cotizador`, con
    // las pruebas cruzadas de `CotizadorTest` detrás.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=3000&retorno_origen=0')
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue()
        // La app declara `costo: number` en su única interfaz y lo guarda para el alta.
        ->and($respuesta->json('costo'))->toBeString()
        ->and($respuesta->json('tiempo_de_demora'))->toBe('30 a 45 minutos');
});

test('the quote charges the return and the money carried', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $simple = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=3000&retorno_origen=0')
        ->json('costo');

    $conRetorno = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=3000&retorno_origen=1')
        ->json('costo');

    $conPlata = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=3000&retorno_origen=0&envia_dinero_monto=50000')
        ->json('costo');

    expect(bccomp($conRetorno, $simple, 2))->toBe(1)
        ->and(bccomp($conPlata, $simple, 2))->toBe(1);
});

test('a distance that is not a number does not reach the tariff', function () {
    // ⚠️ El viejo valida `numeric` y después hace `intval`, así que «abc» y -5 entraban y
    // cotizaban el mínimo.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    foreach (['abc', '-5', '1.5'] as $malo) {
        $this->actingAs($cliente->user, 'sanctum')
            ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia='.$malo.'&retorno_origen=0')
            ->assertStatus(422);
    }
});

// ---------------------------------------------------------------- el alta (v2)

test('the client loads an order and it is born accepted', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta())
        ->assertOk();

    expect($respuesta->json('ok'))->toBeTrue();

    $pedido = Pedido::query()->sole();

    expect($pedido->estado)->toBe(Pedido::ESTADO_ACEPTADO)
        ->and($pedido->plataforma_origen)->toBe(Pedido::PLATAFORMA_APP)
        ->and($pedido->cliente_id)->toBe($cliente->id)
        ->and($pedido->user_id)->toBe($cliente->user_id)
        // `numero` sale de `pedidos_numero_seq` por DEFAULT.
        ->and($pedido->numero)->toBeInt()
        ->and(LogEstadoPedido::query()->where('pedido_id', $pedido->id)->count())->toBe(1);
});

test('quien recibe el pedido se guarda, y vuelve en el detalle', function () {
    // ⚠️ La columna se llama `responsable` por herencia, y ya la llenaban el panel y la
    // API: la app del cliente era la única que no preguntaba, así que el cadete llegaba a
    // una dirección y preguntaba por nadie.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'responsable' => 'Marcela, del segundo piso',
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->responsable)->toBe('Marcela, del segundo piso');

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->assertJsonPath('pedido.responsable', 'Marcela, del segundo piso');
});

test('y si no lo dicen, el pedido entra igual', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta())
        ->assertOk();

    expect(Pedido::query()->sole()->responsable)->toBeNull();
});

test('el teléfono no puede pasar de lo que entra en la columna', function () {
    // ⚠️ La regla decía `max:255` y la columna es de 20: un teléfono largo pasaba la
    // validación y moría en el insert.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'telefono' => str_repeat('3', 21),
        ]))
        ->assertStatus(422);

    expect(Pedido::query()->count())->toBe(0);
});

test('the addresses are built the way the printed slip reads them', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_origen_depto' => '3B',
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->direccion)->toBe('San Luis 312 3B, San Miguel de Tucumán')
        // ⚠️ El sistema viejo pregunta `has('direccion_destino_depto')`, y `has()` es
        // verdadero cuando la clave está aunque valga null: la app la manda siempre, así que
        // la dirección quedaba con un espacio de más antes de la coma.
        ->and($pedido->destino)->toBe('Muñecas 500, San Miguel de Tucumán');
});

test('the money fields land as text, with null where nothing came', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'costo' => '4500.5',
            'envia_dinero_monto' => '20000',
            'valor_declarado' => null,
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->valor)->toBe('4500.50')
        ->and($pedido->garantia)->toBe('20000.00')
        ->and($pedido->valor_declarado)->toBeNull();
});

test('the depto rules point at the fields the app actually sends', function () {
    // ⚠️ El sistema viejo valida `direccion_origen_detalle` y `direccion_destino_detalle`,
    // que nadie manda; la app manda `..._depto`, que es lo que el código después lee. O sea
    // que el depto entraba sin control de tipo ni de largo. Allá quedó anotado como «TODO:
    // Fixear en una V3».
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_origen_depto' => str_repeat('Torre 2 - departamento 3B, ', 3),
        ]))
        ->assertStatus(422);

    expect($respuesta->json('code'))->toBe(422)
        /*
        | ⚠️ Con mayúscula, porque el mensaje arranca con el nombre del campo y la
        | plantilla de `lang/es/validation.php` usa `:Attribute`, que lo capitaliza.
        |
        | Desde el 2026-12-02 este mensaje viene en castellano —«Departamento (A) no puede
        | tener más de 50 caracteres.»—. Antes salía en inglés: `max` no estaba traducido y
        | caía al idioma de respaldo. Lo lee la app del cliente, así que el cambio se ve en
        | el teléfono.
        */
        ->and($respuesta->json('error.direccion_origen_depto.0'))->toContain('Departamento (A)');

    expect(Pedido::query()->count())->toBe(0);
});

test('the errors name the fields the way the person sees them', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_destino_calle_altura' => '',
        ]))
        ->assertStatus(422);

    expect($respuesta->json('error.direccion_destino_calle_altura.0'))->toContain('calle y altura (B)');
});

// ------------------------------------------------- hasta cuánta plata (v2, API 2/7)

/*
| Los tres montos del alta: el `costo`, la plata que lleva el cadete y el valor declarado.
|
| ⚠️ **Los tres se validaban `numeric|min:…` sin `max`**, y las tres columnas son
| `numeric(12,2)`: un monto de catorce dígitos pasaba la validación, llegaba al insert y
| PostgreSQL lo rechazaba con «numeric field overflow». Un 500 que era una validación que
| faltaba.
|
| ⚠️ **Y acá pega más fuerte que en la API de integración, porque el `costo` lo manda el
| teléfono y el servidor se lo cree** (COT-1): es el precio, entrando por la misma puerta sin
| techo. Ver `App\Support\Monto`.
*/

test('ninguno de los tres montos puede pasar de lo que entra en la columna', function (string $campo) {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();
    $pasado = bcadd(Monto::maximo(), '0.01', 2);

    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([$campo => $pasado]))
        ->assertStatus(422);

    expect($respuesta->json('error.'.$campo.'.0'))
        // El mensaje dice la cifra, porque un «demasiado grande» sin número no se puede
        // corregir. Desde el 2026-12-02 además está en castellano:
        // `lang/es/validation.php` ya traduce `max`, que es lo que faltaba.
        ->toContain(Monto::comoTexto(Monto::maximo()))
        ->and(Pedido::query()->count())->toBe(0);
})->with(['costo', 'envia_dinero_monto', 'valor_declarado']);

test('y el del borde justo se guarda, con el precio que la columna aguanta', function () {
    // ⚠️ La otra mitad: un tope de más deja volver el 500 y un tope de menos rechaza plata
    // que la columna aceptaba. El valor del borde tiene que entrar.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'costo' => Monto::maximo(),
            'envia_dinero_monto' => Cotizador::garantiaMaxima(),
            'valor_declarado' => Monto::maximo(),
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->valor)->toBe(Monto::maximo())
        ->and($pedido->garantia)->toBe(Cotizador::garantiaMaxima())
        ->and($pedido->valor_declarado)->toBe(Monto::maximo());
});

test('la cotización tampoco acepta una garantía sin techo', function () {
    // Sin esto contestaba 200 con un precio que después el alta no podía guardar. Cotizar lo
    // que no se puede dar de alta no es una cotización.
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();
    $pasado = bcadd(Cotizador::garantiaMaxima(), '0.01', 2);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=3000&retorno_origen=0&envia_dinero_monto='.$pasado)
        ->assertStatus(422);
});

// --------------------------------------------------- el punto de cada extremo (v2)

/*
| Lo que hasta ahora se tiraba: la app manda los campos separados y además tiene el
| `place_id` y las coordenadas del autocompletado, y el servidor pegaba todo en un texto y
| perdía el resto. Sin esto no hay «recientes» ni «repetir pedido»: lo único que se podría
| ofrecer como dirección reciente es una tira de texto que para cotizar hay que volver a
| geocodificar, o sea una llamada a Google por cada sugerencia que el cliente toca.
*/

/** El punto de un extremo, como lo tiene la app después de elegir del autocompletado. */
function elPuntoDelExtremo(string $extremo, array $cambios = []): array
{
    return array_merge([
        'direccion_'.$extremo.'_place_id' => 'ChIJ-el-de-'.$extremo,
        'direccion_'.$extremo.'_lat' => -26.8255341,
        'direccion_'.$extremo.'_lon' => -65.2237405,
    ], $cambios);
}

test('the order keeps each end as a stop, and the one line text as well', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_origen_depto' => '3B',
            ...elPuntoDelExtremo('origen'),
            ...elPuntoDelExtremo('destino', [
                'direccion_destino_lat' => -26.81,
                'direccion_destino_lon' => -65.32,
            ]),
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();
    $origen = $pedido->origen();
    $destino = $pedido->destino();

    expect($pedido->paradas->pluck('orden')->all())->toBe([1, 2])
        ->and($origen->calle_altura)->toBe('San Luis 312')
        ->and($origen->depto)->toBe('3B')
        ->and($origen->localidad)->toBe('San Miguel de Tucumán')
        ->and($origen->lat)->toBe(-26.8255341)
        ->and($origen->lon)->toBe(-65.2237405)
        ->and($origen->place_id)->toBe('ChIJ-el-de-origen')
        ->and($destino->calle_altura)->toBe('Muñecas 500')
        ->and($destino->depto)->toBeNull()
        ->and($destino->lat)->toBe(-26.81)
        ->and($destino->place_id)->toBe('ChIJ-el-de-destino');

    // ⚠️ Y el texto de una línea sigue igual: lo leen el panel, el cadete, la impresión y los
    // listados. Las paradas son el mismo dato desarmado, no su reemplazo.
    expect($pedido->direccion)->toBe('San Luis 312 3B, San Miguel de Tucumán')
        ->and($pedido->destino)->toBe('Muñecas 500, San Miguel de Tucumán');
});

test('an order from the published app, with no point, still goes through', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    // La app que está en los teléfonos calcula el punto, lo usa para cotizar y lo tira: no lo
    // manda. «Sin punto» tiene que seguir siendo un alta válida, y lo va a ser siempre porque
    // los pedidos del panel tampoco lo tienen.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta())
        ->assertOk();

    $pedido = Pedido::query()->sole();

    // ⚠️ Las paradas SÍ se escriben igual, sin punto: la calle y la localidad la app las manda
    // desde siempre y hasta ahora también se perdían dentro del texto. Una parada sin
    // coordenadas es un estado normal y permanente de la tabla.
    expect($pedido->origen()->tienePunto())->toBeFalse()
        ->and($pedido->origen()->place_id)->toBeNull()
        ->and($pedido->destino()->place_id)->toBeNull()
        ->and($pedido->origen()->localidad)->toBe('San Miguel de Tucumán')
        ->and($pedido->origen()->calle_altura)->toBe('San Luis 312');
});

test('a place id without coordinates is refused, but coordinates alone are kept', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    // La mitad inútil: un `place_id` sin coordenadas no se puede ni ubicar en un mapa.
    $respuesta = $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_origen_place_id' => 'ChIJ-sin-coordenadas',
        ]))
        ->assertStatus(422);

    expect($respuesta->json('error'))->toHaveKeys([
        'direccion_origen_lat',
        'direccion_origen_lon',
    ]);

    expect(Pedido::query()->count())->toBe(0);

    // ⚠️ Al revés sí vale, y es importante que valga: un par de coordenadas solo ya es un punto
    // al que se puede ir y por el que se puede rutear. Es lo que manda la API de integración
    // cuando el consumidor da coordenadas en vez de texto.
    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_origen_lat' => -26.83,
            'direccion_origen_lon' => -65.2,
        ]))
        ->assertOk();

    $pedido = Pedido::query()->sole();

    expect($pedido->origen()->lat)->toBe(-26.83)
        ->and($pedido->origen()->lon)->toBe(-65.2)
        ->and($pedido->origen()->place_id)->toBeNull();
});

test('half a coordinate is not a point', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta([
            'direccion_destino_lat' => -26.83,
        ]))
        ->assertStatus(422)
        ->assertJsonPath('code', 422);

    expect(Pedido::query()->count())->toBe(0);
});

test('a coordinate outside the planet does not reach the table', function () {
    laTarifaDeLaApp();

    $cliente = unClienteConPedidos();

    foreach ([
        ['direccion_origen_lat' => 91, 'direccion_origen_lon' => -65.2],
        ['direccion_origen_lat' => -26.8, 'direccion_origen_lon' => 181],
    ] as $cambio) {
        $this->actingAs($cliente->user, 'sanctum')
            ->postJson('/api/v2/clientesapp/pedidos', elFormularioDeAlta($cambio))
            ->assertStatus(422);
    }

    expect(Pedido::query()->count())->toBe(0);
});

// ------------------------------------------------------- repetir un pedido (4/8)

/*
| «Pedir otro igual»: el detalle trae el prellenado del alta, y el alta vuelve a cotizar.
|
| ⚠️ **No viaja el precio**, y es la decisión que más importa: el de un pedido de la semana
| pasada no vale hoy. Mostrarlo como si valiera sería peor que no ofrecer la función.
*/

/** Le pone al pedido las dos paradas con punto, como las deja el alta de la app nueva. */
function conLasDosParadas(Pedido $pedido, array $origen = [], array $destino = []): Pedido
{
    ParadaPedido::factory()->create(array_merge([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'San Miguel de Tucumán',
        'lat' => -26.8255341,
        'lon' => -65.2237405,
        'place_id' => 'ChIJ-el-origen',
    ], $origen));

    ParadaPedido::factory()->create(array_merge([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_DESTINO,
        'calle_altura' => 'Muñecas 500',
        'depto' => null,
        'localidad' => 'Yerba Buena',
        'lat' => -26.81,
        'lon' => -65.32,
        'place_id' => 'ChIJ-el-destino',
    ], $destino));

    return $pedido;
}

test('the detail carries what it takes to order the same thing again', function () {
    $cliente = unClienteConPedidos();

    $pedido = conLasDosParadas(unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO, [
        'tipo_paquete' => 'Caja',
        'peso_paquete' => 'Hasta 5 kg',
        'retorno_origen' => true,
    ]));

    $repetir = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->json('pedido.repetir');

    expect($repetir['origen'])->toMatchArray([
        'calle_altura' => 'San Luis 312',
        'depto' => '3B',
        'localidad' => 'San Miguel de Tucumán',
        'direccion' => 'San Luis 312 3B, San Miguel de Tucumán',
        'place_id' => 'ChIJ-el-origen',
    ])
        ->and($repetir['destino']['place_id'])->toBe('ChIJ-el-destino')
        ->and($repetir['destino']['depto'])->toBeNull()
        // El tipo, el peso y el retorno: lo que el cliente no tiene que volver a elegir.
        ->and($repetir['tipo_paquete'])->toBe('Caja')
        ->and($repetir['peso_paquete'])->toBe('Hasta 5 kg')
        ->and($repetir['retorno_origen'])->toBeTrue();

    // ⚠️ Y el precio NO está. El alta re-cotiza siempre: la tarifa cambia y la distancia se
    // recalcula.
    expect($repetir)->not->toHaveKey('costo')
        ->and($repetir)->not->toHaveKey('valor');
});

test('an order from before 3/8 cannot be repeated, and says so', function () {
    $cliente = unClienteConPedidos();

    // Son los 971.357 que ya existen más todos los que siga mandando la app publicada. El
    // campo viaja en null igual: la pantalla necesita saberlo al DIBUJAR el botón, no al
    // tocarlo. Que no aparezca es mejor que que aparezca y falle.
    $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->assertJsonPath('pedido.repetir', null);
});

test('an order with coordinates but no place id cannot be repeated either', function () {
    $cliente = unClienteConPedidos();

    // ⚠️ Hace falta el `place_id` y no las coordenadas: es lo que deja que el alta vuelva a
    // cotizar por el mismo camino que la primera vez. Un `place_id` de un comercio conoce su
    // acceso, y un par de coordenadas se engancha al segmento de calle más cercano, así que
    // repetir por coordenadas podría dar otra ruta y otro precio que el original.
    $pedido = conLasDosParadas(
        unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO),
        destino: ['place_id' => null],
    );

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->assertJsonPath('pedido.repetir', null);
});

test('an order with only one end registered cannot be repeated', function () {
    $cliente = unClienteConPedidos();

    $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO);

    ParadaPedido::factory()->conElPunto()->create([
        'pedido_id' => $pedido->id,
        'orden' => ParadaPedido::ORDEN_DEL_ORIGEN,
    ]);

    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$pedido->id)
        ->assertOk()
        ->assertJsonPath('pedido.repetir', null);
});

test('the list does not carry the prefill, because it would multiply the response', function () {
    $cliente = unClienteConPedidos();

    conLasDosParadas(unPedidoDelCliente($cliente, Pedido::ESTADO_FINALIZADO));

    // El listado de un cliente habitual son cientos de pedidos, y esa pantalla no dibuja el
    // botón. El prellenado es del detalle.
    $pedidos = $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/getpedidos')
        ->assertOk()
        ->json('pedidos');

    expect($pedidos[0])->not->toHaveKey('repetir');
});

test('the prefill of another client is not reachable', function () {
    $cliente = unClienteConPedidos();
    $otro = unClienteConPedidos(['telefono' => '3810000000'], 'otro-repetir@example.test');

    $suyo = conLasDosParadas(unPedidoDelCliente($otro, Pedido::ESTADO_FINALIZADO));

    // La misma regla del resto del detalle: 404 y no 403, porque los ids son correlativos.
    $this->actingAs($cliente->user, 'sanctum')
        ->getJson('/api/clientesapp/pedidos/'.$suyo->id)
        ->assertNotFound();
});

// ------------------------------------------------------------------- la puerta

test('all six need a token and the client role', function () {
    $cliente = unClienteConPedidos();
    $pedido = unPedidoDelCliente($cliente, Pedido::ESTADO_COTIZADO);

    $this->getJson('/api/clientesapp/getpedidos')->assertUnauthorized();
    $this->getJson('/api/clientesapp/pedidos/'.$pedido->id)->assertUnauthorized();
    $this->postJson('/api/clientesapp/pedidos/'.$pedido->id.'/aceptar')->assertUnauthorized();
    $this->deleteJson('/api/clientesapp/pedidos/'.$pedido->id)->assertUnauthorized();
    $this->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=1000&retorno_origen=0')->assertUnauthorized();
    $this->postJson('/api/v2/clientesapp/pedidos', [])->assertUnauthorized();

    // ⚠️ El mismo guard lo usan las tres apps. Ver SEC-13.
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);
    $cadete = User::factory()->create(['rol_id' => $rol->id, 'email' => 'c@example.test']);

    $this->actingAs($cadete, 'sanctum')->getJson('/api/clientesapp/getpedidos')->assertForbidden();
    $this->actingAs($cadete, 'sanctum')
        ->getJson('/api/v2/clientesapp/pedidos/cotizar?distancia=1000&retorno_origen=0')
        ->assertForbidden();
});

test('the dead v1 order creation is not published', function () {
    // ⚠️ Se borró del sistema viejo el 2026-08-11: el último pedido creado por esa vía fue
    // del 2025-01-30 mientras la v2 seguía activa. Ver DEP-2.
    $cliente = unClienteConPedidos();

    $this->actingAs($cliente->user, 'sanctum')
        ->postJson('/api/clientesapp/pedidos', elFormularioDeAlta())
        ->assertNotFound();
});
