<?php

use App\Models\Cadete;
use App\Models\Rol;
use App\Models\User;
use App\Services\DispositivoDelCadete;
use App\Support\VersionDeLaApp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/*
| Desde qué teléfono trabaja el cadete, y una sola sesión por cuenta.
|
| ⚠️ **Todo lo que se guarda acá lo escribe el teléfono.** Estos tests fijan que se guarde
| y cómo, no que sea verdad: un APK modificado informa el modelo que quiera. Es inventario
| y soporte, no evidencia.
*/

const UA_DEL_TELEFONO = 'Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP2A.260605.016)';

const UA_DEL_OTRO_TELEFONO = 'Dalvik/2.1.0 (Linux; U; Android 14; Pixel 8 Build/AP2A.240805.005)';

/** Un cadete con su cuenta, para probar lo del teléfono.
 *
 * ⚠️ Con nombre propio y largo porque una función declarada en un archivo de tests es
 * GLOBAL: `unCadeteConTelefono` ya estaba tomada por `AvisosAlTelefonoTest`, y el choque
 * no aparece corriendo este archivo solo, sólo al correr la suite entera.
 */
function unCadeteDelDispositivo(array $delCadete = [], array $delUsuario = []): Cadete
{
    $rol = Rol::query()->firstOrCreate(['rol' => Rol::CADETE], ['display_rol' => 'Cadete']);

    $usuario = User::factory()->create(array_merge([
        'rol_id' => $rol->id,
        'email' => 'deltelefono@example.test',
        'password' => 'LaClaveDelCadete.1',
    ], $delUsuario));

    return Cadete::factory()->create(array_merge([
        'user_id' => $usuario->id,
        'numero_movil' => 91,
        'estado' => Cadete::ESTADO_INACTIVO,
        'modalidad_cobranza' => Cadete::COBRANZA_SEMANAL,
    ], $delCadete));
}

/** Entrar como lo hace la app, con su User-Agent y su versión. */
function elLoginDelTelefono(string $userAgent = UA_DEL_TELEFONO, ?string $version = '2.3.19'): string
{
    $cabeceras = ['User-Agent' => $userAgent];

    if ($version !== null) {
        $cabeceras[VersionDeLaApp::CABECERA] = $version;
    }

    return test()
        ->withHeaders($cabeceras)
        ->postJson('/api/cadetes/login', [
            'email' => 'deltelefono@example.test',
            'password' => 'LaClaveDelCadete.1',
        ])
        ->assertOk()
        ->json('access_token');
}

// ------------------------------------------------------------------- lo que se anota

test('⚠️ el login anota el teléfono y la versión, que hasta ahora se tiraban', function () {
    $cadete = unCadeteDelDispositivo();

    elLoginDelTelefono();

    $cadete->refresh();

    expect($cadete->dispositivo_modelo)->toBe('SM-A556E')
        ->and($cadete->dispositivo_sistema)->toBe('Android 17')
        ->and($cadete->version_app)->toBe('2.3.19')
        // La cadena cruda, que es de lo que se saca todo lo demás y lo único que delata al
        // parser el día que el formato cambie.
        ->and($cadete->dispositivo_user_agent)->toBe(UA_DEL_TELEFONO)
        ->and($cadete->dispositivo_visto_primero_at)->not->toBeNull()
        ->and($cadete->dispositivo_visto_ultimo_at)->not->toBeNull();
});

test('⚠️ la ubicación refresca la versión, y en una sola escritura', function () {
    /*
    | ⚠️ **Es el punto entero de anotar también acá**: la adopción de una versión nueva no
    | se ve hasta que cada cadete vuelva a entrar, y el que deja la app abierta todo el
    | turno no vuelve a entrar nunca.
    |
    | Y el renglón de abajo es lo que mantiene honesto el comentario de `anotar()`: esto
    | corre en el pedido más frecuente del sistema —hasta 120 por minuto por cadete—, así
    | que si alguna vez agrega un `save()` propio, duplica las escrituras de todo el día.
    */
    $cadete = unCadeteDelDispositivo();
    $token = elLoginDelTelefono(version: '2.3.18');

    DB::enableQueryLog();

    test()
        ->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'User-Agent' => UA_DEL_TELEFONO,
            VersionDeLaApp::CABECERA => '2.3.19',
        ])
        ->postJson('/api/actualizarubicacion', ['lat' => '-26.83', 'lon' => '-65.22'])
        ->assertOk();

    $escrituras = array_filter(
        DB::getRawQueryLog(),
        fn (array $consulta): bool => str_contains(mb_strtolower($consulta['raw_query']), 'update "cadetes"'),
    );

    DB::disableQueryLog();

    expect($cadete->refresh()->version_app)->toBe('2.3.19')
        ->and($escrituras)->toHaveCount(1);
});

test('⚠️ un pedido sin User-Agent no borra el teléfono que ya sabíamos', function () {
    // Pasa de verdad: cualquier cosa que no sea la app —un chequeo, un `curl`— llega sin un
    // UA que el parser entienda. Borrar el modelo ahí dejaría la ficha en blanco por un
    // pedido que no era del cadete.
    $cadete = unCadeteDelDispositivo();
    $token = elLoginDelTelefono();

    test()
        ->withHeaders(['Authorization' => 'Bearer '.$token, 'User-Agent' => 'curl/8.5.0'])
        ->postJson('/api/actualizarubicacion', ['lat' => '-26.83', 'lon' => '-65.22'])
        ->assertOk();

    expect($cadete->refresh()->dispositivo_modelo)->toBe('SM-A556E')
        ->and($cadete->dispositivo_sistema)->toBe('Android 17')
        // El crudo sí se pisa: es lo que llegó, y mentir ahí sería tapar el problema.
        ->and($cadete->dispositivo_user_agent)->toBe('curl/8.5.0');
});

test('⚠️ y una app vieja, que no manda la cabecera, no borra la versión informada antes', function () {
    // Null es «esta app no contesta», no «no tiene versión». El teléfono no se
    // desactualiza solo.
    $cadete = unCadeteDelDispositivo();
    $token = elLoginDelTelefono(version: '2.3.19');

    test()
        ->withHeaders(['Authorization' => 'Bearer '.$token, 'User-Agent' => UA_DEL_TELEFONO])
        ->postJson('/api/actualizarubicacion', ['lat' => '-26.83', 'lon' => '-65.22'])
        ->assertOk();

    expect($cadete->refresh()->version_app)->toBe('2.3.19');
});

test('⚠️ cambiar de teléfono reinicia «con este teléfono desde»', function () {
    $cadete = unCadeteDelDispositivo();

    Carbon::setTestNow('2026-12-01 10:00:00');
    elLoginDelTelefono();

    $estrenado = $cadete->refresh()->dispositivo_visto_primero_at;

    Carbon::setTestNow('2026-12-20 10:00:00');
    elLoginDelTelefono(UA_DEL_OTRO_TELEFONO);

    $cadete->refresh();

    // Si se quedara con la fecha del anterior, el aparato recién estrenado figuraría desde
    // hace tres semanas, que es justo lo que uno va a mirar cuando llamen a soporte.
    expect($cadete->dispositivo_modelo)->toBe('Pixel 8')
        ->and($cadete->dispositivo_visto_primero_at->format('Y-m-d'))->toBe('2026-12-20')
        ->and($estrenado->format('Y-m-d'))->toBe('2026-12-01');

    Carbon::setTestNow();
});

test('y el mismo teléfono con un parche de Android no cuenta como otro', function () {
    $cadete = unCadeteDelDispositivo();

    Carbon::setTestNow('2026-12-01 10:00:00');
    elLoginDelTelefono();

    Carbon::setTestNow('2026-12-20 10:00:00');
    elLoginDelTelefono('Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP3B.270101.001)');

    expect($cadete->refresh()->dispositivo_visto_primero_at->format('Y-m-d'))->toBe('2026-12-01');

    Carbon::setTestNow();
});

// -------------------------------------------------------------- una sola sesión

test('⚠️ entrar en otro teléfono cierra la sesión del anterior', function () {
    /*
    | ⚠️ **Esto deja al teléfono viejo con un 401 que no sabe explicar**, y si tenía un
    | pedido encima lo pierde de la pantalla. Está decidido a sabiendas: `cadetes.fcm_token`
    | es una sola columna, así que ese teléfono ya se había quedado sin avisos de pedidos y
    | seguía igual pudiendo ponerse activo y mandar ubicación.
    */
    unCadeteDelDispositivo();

    $viejo = elLoginDelTelefono();
    $nuevo = elLoginDelTelefono(UA_DEL_OTRO_TELEFONO);

    expect($viejo)->not->toBe($nuevo);

    test()
        ->withHeaders(['Authorization' => 'Bearer '.$viejo])
        ->postJson('/api/actualizarubicacion', ['lat' => '-26.83', 'lon' => '-65.22'])
        ->assertUnauthorized();

    test()
        ->withHeaders(['Authorization' => 'Bearer '.$nuevo])
        ->postJson('/api/actualizarubicacion', ['lat' => '-26.83', 'lon' => '-65.22'])
        ->assertOk();
});

test('⚠️ pero no le cierra la sesión de la app de clientes a quien es las dos cosas', function () {
    // Son 6 de 7.316 cuentas, y es la misma persona. Sacarla de una app que no tiene nada
    // que ver con la regla de «un teléfono por cadete» sería un daño colateral gratis.
    $cadete = unCadeteDelDispositivo();

    $deClientes = $cadete->user->createToken('app-clientes')->plainTextToken;

    elLoginDelTelefono();

    expect($cadete->user->tokens()->where('name', 'app-clientes')->count())->toBe(1)
        ->and($deClientes)->toBeString();
});

test('el token recién emitido no se borra a sí mismo', function () {
    // El orden importa: cerrar las sesiones DESPUÉS de emitir dejaría al cadete con un
    // token que el servidor ya no conoce, o sea sin poder trabajar desde ningún teléfono.
    $cadete = unCadeteDelDispositivo();

    elLoginDelTelefono();

    expect($cadete->user->tokens()->where('name', DispositivoDelCadete::NOMBRE_DEL_TOKEN)->count())
        ->toBe(1);
});
