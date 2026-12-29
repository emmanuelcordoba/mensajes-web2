<?php

use App\Support\DispositivoDelUserAgent;

/*
| Qué teléfono es, leído del User-Agent.
|
| ⚠️ **Las dos formas del UA no son una hipótesis.** La primera es la medida contra
| producción el 2026-12-17 en un `POST /api/actualizarubicacion` real, y llega porque la app
| tiene `CapacitorHttp.enabled: true` —parte del arreglo de la ubicación en segundo plano—.
| La segunda es la que saldría del WebView el día que alguien toque esa opción. Un parser
| que entendiera sólo una se quedaría mudo en silencio, llenando las columnas de null sin
| que nada falle, y por eso las dos están fijadas acá.
*/

const UA_DALVIK = 'Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP2A.260605.016)';

const UA_WEBVIEW = 'Mozilla/5.0 (Linux; Android 14; SM-A556B) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36';

test('⚠️ el User-Agent de Java, que es el que llega hoy de la app', function () {
    $dispositivo = DispositivoDelUserAgent::de(UA_DALVIK);

    expect($dispositivo->modelo)->toBe('SM-A556E')
        ->and($dispositivo->sistema)->toBe('Android 17')
        ->and($dispositivo->crudo)->toBe(UA_DALVIK)
        ->and($dispositivo->conocido())->toBeTrue();
});

test('⚠️ y el del WebView, que es el que llegaría si alguien toca CapacitorHttp', function () {
    $dispositivo = DispositivoDelUserAgent::de(UA_WEBVIEW);

    // ⚠️ Acá el modelo NO viene con `Build/…` pegado atrás, y en el de Dalvik sí. Es la
    // diferencia que hace que un solo patrón no alcance.
    expect($dispositivo->modelo)->toBe('SM-A556B')
        ->and($dispositivo->sistema)->toBe('Android 14');
});

test('un iPhone, para el día que haya', function () {
    $dispositivo = DispositivoDelUserAgent::de(
        'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15',
    );

    // El guion bajo es como iOS escribe el punto.
    expect($dispositivo->sistema)->toBe('iOS 17.0')
        ->and($dispositivo->modelo)->toBe('iPhone');
});

test('sin User-Agent no se inventa nada', function () {
    foreach ([null, '', '   '] as $nada) {
        $dispositivo = DispositivoDelUserAgent::de($nada);

        expect($dispositivo->modelo)->toBeNull()
            ->and($dispositivo->sistema)->toBeNull()
            ->and($dispositivo->crudo)->toBeNull()
            ->and($dispositivo->conocido())->toBeFalse();
    }
});

test('⚠️ un User-Agent que no se entiende igual se guarda crudo', function () {
    // Es la única forma de enterarse de que el formato cambió: si el modelo está vacío y
    // esto no, el que dejó de servir es el parser.
    $dispositivo = DispositivoDelUserAgent::de('curl/8.5.0');

    expect($dispositivo->modelo)->toBeNull()
        ->and($dispositivo->sistema)->toBeNull()
        ->and($dispositivo->crudo)->toBe('curl/8.5.0')
        ->and($dispositivo->conocido())->toBeFalse();
});

test('⚠️ los saltos de línea no sobreviven, que es por donde se parte un renglón de log', function () {
    $dispositivo = DispositivoDelUserAgent::de("Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E)\r\nTope de pedidos superado");

    expect($dispositivo->crudo)->not->toContain("\n")
        ->and($dispositivo->crudo)->not->toContain("\r")
        ->and($dispositivo->modelo)->toBe('SM-A556E');
});

test('y una cadena larguísima se recorta a lo que entra en la columna', function () {
    $dispositivo = DispositivoDelUserAgent::de(str_repeat('a', 2000));

    expect(mb_strlen((string) $dispositivo->crudo))->toBe(DispositivoDelUserAgent::LARGO_DEL_CRUDO);
});

test('⚠️ la huella no cambia porque Android reciba un parche', function () {
    /*
    | La huella es lo que decide si el teléfono es otro, y con eso si «con este teléfono
    | desde» vuelve a empezar. El número de build cambia solo cuando Android se actualiza:
    | si entrara en la huella, cada parche de seguridad parecería un teléfono nuevo.
    */
    $antes = DispositivoDelUserAgent::de('Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP2A.260605.016)');
    $despues = DispositivoDelUserAgent::de('Dalvik/2.1.0 (Linux; U; Android 17; SM-A556E Build/CP3B.270101.001)');

    expect($antes->huella())->toBe($despues->huella());
});

test('pero un modelo distinto sí es otro teléfono', function () {
    $uno = DispositivoDelUserAgent::de(UA_DALVIK);
    $otro = DispositivoDelUserAgent::de('Dalvik/2.1.0 (Linux; U; Android 17; Pixel 8 Build/AP2A.240805.005)');

    expect($uno->huella())->not->toBe($otro->huella())
        ->and($otro->modelo)->toBe('Pixel 8');
});
