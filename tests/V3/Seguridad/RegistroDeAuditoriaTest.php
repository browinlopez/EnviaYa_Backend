<?php

// `scripts/rutas_sin_uso.php` lee este registro: si cambia su forma, el informe sale en cero.

use App\Http\Middleware\AuditApiRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

// Nombre distinto cada vez: en Windows Monolog deja el descriptor abierto y no se puede borrar.
function registroDePrueba(): string
{
    $ruta = storage_path('logs/prueba-auditoria-'.uniqid().'.log');

    config([
        'logging.channels.audit.driver' => 'single',
        'logging.channels.audit.path' => $ruta,
    ]);

    // Es `forgetChannel` y no `forgetDrivers`: el canal ya resuelto seguiría en el fichero real.
    Log::forgetChannel('audit');

    return $ruta;
}

function loQueSeRegistro(string $verbo, string $ruta, int $estado = 200): string
{
    $fichero = registroDePrueba();

    (new AuditApiRequest)->handle(
        Request::create('/'.$ruta, $verbo),
        fn () => new Response('ok', $estado),
    );

    $contenido = file_exists($fichero) ? file_get_contents($fichero) : '';

    // Primero se suelta el canal y su descriptor; después se borra.
    Log::forgetChannel('audit');

    if (file_exists($fichero)) {
        @unlink($fichero);
    }

    return $contenido;
}

test('una escritura queda registrada', function () {
    expect(loQueSeRegistro('PUT', 'v1/businesses/update'))->toContain('v1/businesses/update');
});

test('una lectura cualquiera NO queda registrada', function () {
    // Sin el filtro de verbo cada GET escribiría una línea y el registro no serviría.
    expect(loQueSeRegistro('GET', 'v1/negocio/pedidos'))->toBe('');
});

test('NINGUNA lectura queda registrada: ya no hay excepciones', function () {
    // Las nueve lecturas vigiladas se retiraron el 2026-11-11: varias áreas prueban que no queda una.
    foreach ([
        'v1/negocio/pedidos',
        'v1/admin/overview',
        'v1/businesses/index',
        'v1/domiciliaries/pedidos',
        'v1/conjunto/resumen',
    ] as $ruta) {
        expect(loQueSeRegistro('GET', $ruta))->toBe('');
    }
});

test('la ruta de alto volumen sigue fuera', function () {
    // La posición del domiciliario es un ping cada pocos segundos, no una acción de nadie.
    expect(loQueSeRegistro('POST', 'v1/orders/geolocation'))->toBe('');
});

test('la linea tiene la forma que el informe espera', function () {
    $linea = loQueSeRegistro('POST', 'v1/businesses/show', 404);

    // Los mismos `preg_match` de scripts/rutas_sin_uso.php.
    expect($linea)->toMatch('~^\[[\d-]+ [\d:]+\] \w+\.~');

    preg_match('~"path":"([^"]+)"~', $linea, $p);
    expect($p[1] ?? null)->toBe('v1/businesses/show');

    preg_match('~"method":"(\w+)"~', $linea, $v);
    expect($v[1] ?? null)->toBe('POST');

    preg_match('~"status":(\d+)~', $linea, $s);
    expect($s[1] ?? null)->toBe('404');
});

test('el estado de la respuesta queda tal cual, no solo los exitos', function () {
    // Una ruta llamada siempre con 422 es un cliente confundido, no un consumidor vivo.
    expect(loQueSeRegistro('POST', 'v1/ayuda', 422))->toContain('"status":422');
});
