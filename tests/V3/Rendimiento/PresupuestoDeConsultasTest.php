<?php

declare(strict_types=1);

use App\Support\PresupuestoDeConsultas;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Una petición que se pasa del tiempo en base queda anotada sin la SQL ni sus parámetros.
function registroDeRendimiento(): string
{
    $ruta = storage_path('logs/prueba-rendimiento-'.uniqid().'.log');

    config([
        'logging.channels.rendimiento.driver' => 'single',
        'logging.channels.rendimiento.path' => $ruta,
        'logging.channels.rendimiento.level' => 'debug',
    ]);

    Log::forgetChannel('rendimiento');

    return $ruta;
}

function reiniciarElContador(): void
{
    DB::connection()->resetTotalQueryDuration();
    DB::connection()->allowQueryDurationHandlersToRunAgain();
}

function loQueAnotoElPresupuesto(float $presupuestoMs): string
{
    $fichero = registroDeRendimiento();

    Sanctum::actingAs(Personas::con(2));

    reiniciarElContador();
    PresupuestoDeConsultas::vigilar($presupuestoMs);

    test()->getJson('/v1/negocio/me');

    $contenido = file_exists($fichero) ? file_get_contents($fichero) : '';

    Log::forgetChannel('rendimiento');

    if (file_exists($fichero)) {
        @unlink($fichero);
    }

    return $contenido;
}

test('pasado el presupuesto, la peticion queda anotada', function () {
    $linea = loQueAnotoElPresupuesto(0.01);

    expect($linea)
        ->toContain('presupuesto de consultas excedido')
        ->toContain('"ruta":"v1/negocio/me"')
        ->toContain('"presupuesto_ms":0.01');
});

test('con el presupuesto en cero no se anota nada', function () {
    expect(loQueAnotoElPresupuesto(0))->toBe('');
});

test('el aviso NO lleva la SQL ni los parametros', function () {
    $linea = loQueAnotoElPresupuesto(0.01);

    expect($linea)
        ->not->toContain('select ')
        ->not->toContain('bindings')
        ->not->toContain('@example')
        ->not->toContain('password')
        ->not->toContain('remember_token');
});

test('anota la ruta con su marcador, no el id de nadie', function () {
    $fichero = registroDeRendimiento();

    Sanctum::actingAs(Personas::con(2));

    reiniciarElContador();
    PresupuestoDeConsultas::vigilar(0.01);

    test()->getJson('/v1/negocio/domiciliarios/9999');

    $linea = file_exists($fichero) ? file_get_contents($fichero) : '';
    Log::forgetChannel('rendimiento');
    @unlink($fichero);

    expect($linea)->toContain('{id}');
    expect($linea)->not->toContain('9999');
});

test('escribe los dos numeros con los que se interpreta el aviso', function () {
    $linea = loQueAnotoElPresupuesto(0.01);

    preg_match('~"ms_al_cruzar":([\d.]+)~', $linea, $acumulado);
    preg_match('~"cruzo_con_ms":([\d.]+)~', $linea, $cruzo);

    expect($acumulado[1] ?? null)->not->toBeNull();
    expect($cruzo[1] ?? null)->not->toBeNull();
    expect((float) $acumulado[1])->toBeGreaterThanOrEqual((float) $cruzo[1]);
});

afterEach(function () {
    DB::connection()->allowQueryDurationHandlersToRunAgain();
});
