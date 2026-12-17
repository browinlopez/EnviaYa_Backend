<?php

// Ya falló en producción: el panel quedó fuera de CORS y el navegador bloqueaba todo sin avisar.

use Illuminate\Support\Facades\Config;
use Illuminate\Testing\TestResponse;

function preflight(string $origen): TestResponse
{
    return test()->call('OPTIONS', '/v1/app/config', [], [], [], [
        'HTTP_ORIGIN' => $origen,
        'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'authorization,content-type',
    ]);
}

test('el patrón de fábrica cubre el dominio y todos sus subdominios', function () {
    foreach ([
        'https://vecipaya.com',
        'https://www.vecipaya.com',
        'https://admin.vecipaya.com',
        'https://aliados.vecipaya.com',
        'https://api.vecipaya.com',
        'https://ws.vecipaya.com',
        'https://tablero.vecipaya.com', // aún no existe: el patrón evita mantener una lista a mano
    ] as $origen) {
        expect(preflight($origen)->headers->get('Access-Control-Allow-Origin'))
            ->toBe($origen, "debería autorizar {$origen}");
    }
});

test('deja fuera cualquier otro dominio', function () {
    foreach ([
        'https://sitio-malicioso.example',
        'https://vecipaya.com.malicioso.example', // el dominio propio como prefijo de otro
        'https://malicioso-vecipaya.com',
    ] as $origen) {
        expect(preflight($origen)->headers->get('Access-Control-Allow-Origin'))
            ->not->toBe($origen, "NO debería autorizar {$origen}");
    }
});

test('no autoriza el mismo dominio sin cifrar', function () {
    // Con credenciales, aceptar http haría viajar la sesión en claro.
    expect(preflight('http://vecipaya.com')->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('http://vecipaya.com');
});

test('el patrón sigue al dominio configurado en SITIO_URL', function () {
    Config::set('cors.allowed_origins_patterns', ['#^https://([a-z0-9-]+\.)*otrodominio\.com$#i']);

    expect(preflight('https://panel.otrodominio.com')->headers->get('Access-Control-Allow-Origin'))
        ->toBe('https://panel.otrodominio.com');
});

test('una lista explícita sigue mandando cuando se configura', function () {
    Config::set('cors.allowed_origins', ['https://solo-este.example']);
    Config::set('cors.allowed_origins_patterns', []);

    expect(preflight('https://solo-este.example')->headers->get('Access-Control-Allow-Origin'))
        ->toBe('https://solo-este.example');

    expect(preflight('https://admin.vecipaya.com')->headers->get('Access-Control-Allow-Origin'))
        ->not->toBe('https://admin.vecipaya.com');
});

test('cubre las rutas que los navegadores necesitan', function () {
    // Sin `broadcasting/auth` el panel conecta el websocket y no recibe nada.
    expect(config('cors.paths'))
        ->toContain('v1/*')
        ->toContain('broadcasting/auth');
});

test('no se puede abrir con comodín', function () {
    // Con credenciales el navegador rechaza `*`: rompería todo en silencio.
    expect(config('cors.supports_credentials'))->toBeTrue()
        ->and(config('cors.allowed_origins'))->not->toContain('*');
});

test('el navegador recuerda la consulta previa en vez de repetirla en cada petición', function () {
    preflight('https://admin.vecipaya.com')->assertNoContent()->assertHeader('Access-Control-Max-Age', '7200');
});
