<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\MediosDePago;
use App\Support\PercentilesDeLatencia;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// La medida va al registro de producción: lleva la ruta y el tiempo, nunca datos de nadie.
function registroDeLatencia(): string
{
    $ruta = storage_path('logs/prueba-latencia-'.uniqid().'.log');

    config([
        'rendimiento.medir_peticiones' => true,
        'rendimiento.muestreo' => 1.0,
        'logging.channels.latencia.driver' => 'single',
        'logging.channels.latencia.path' => $ruta,
        'logging.channels.latencia.level' => 'info',
    ]);

    Log::forgetChannel('latencia');

    return $ruta;
}

function lineasDeLatencia(string $ruta): array
{
    Log::forgetChannel('latencia');

    return is_file($ruta) ? PercentilesDeLatencia::leer($ruta) : [];
}

it('anota una linea por peticion con la ruta, el verbo y el estado', function () {
    $log = registroDeLatencia();

    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/paymentMethods')->assertOk();

    $lineas = lineasDeLatencia($log);

    expect($lineas)->toHaveCount(1);
    expect($lineas[0]['ruta'])->toBe('v1/paymentMethods');
    expect($lineas[0]['verbo'])->toBe('GET');
    expect($lineas[0]['estado'])->toBe(200);
    expect($lineas[0]['ms'])->toBeGreaterThan(0);
    expect($lineas[0])->toHaveKeys(['consultas', 'ms_base']);

    @unlink($log);
});

it('escribe el patron de la ruta y nunca el id que venia en la URI', function () {
    $log = registroDeLatencia();

    $this->getJson('/v1/admin/orders/987654321')->assertUnauthorized();

    expect(file_get_contents($log))->not->toContain('987654321');
    expect(lineasDeLatencia($log)[0]['ruta'])->toBe('v1/admin/orders/{id}');

    @unlink($log);
});

it('dice «sin ruta» cuando la URI no empareja con ninguna', function () {
    $log = registroDeLatencia();

    $this->getJson('/v1/esto-no-existe/abc123')->assertNotFound();

    $lineas = lineasDeLatencia($log);

    expect($lineas[0]['ruta'])->toBe('sin ruta');
    expect(file_get_contents($log))->not->toContain('abc123');

    @unlink($log);
});

it('no escribe SQL, ni parametros, ni correos, ni quien pidio', function () {
    $log = registroDeLatencia();

    $user = Personas::con(1);
    Sanctum::actingAs($user);

    $this->getJson('/v1/user/profile');

    expect(file_get_contents($log))
        ->not->toContain('select ')
        ->not->toContain('bindings')
        ->not->toContain($user->email)
        ->not->toContain('password')
        ->not->toContain('remember_token');

    @unlink($log);
});

it('cuenta las consultas de ESTA peticion, y cuenta alguna', function () {
    $log = registroDeLatencia();

    Sanctum::actingAs(Personas::con(1));

    // Ajustes y medios van en caché: se olvidan antes de cada una para que hagan lo mismo.
    foreach ([1, 2] as $vez) {
        Ajustes::olvidar();
        MediosDePago::olvidar();
        $this->getJson('/v1/paymentMethods')->assertOk();
    }

    $lineas = lineasDeLatencia($log);

    expect($lineas)->toHaveCount(2);
    expect($lineas[0]['consultas'])->toBeGreaterThan(0);
    expect($lineas[1]['consultas'])->toBe($lineas[0]['consultas']);

    expect($lineas[0]['ms_base'])->toBeGreaterThan(0);

    @unlink($log);
});

it('no anota nada con la medida apagada ni con el muestreo en cero', function () {
    $log = registroDeLatencia();
    config(['rendimiento.medir_peticiones' => false]);

    $this->getJson('/v1/paymentMethods');

    expect(lineasDeLatencia($log))->toBe([]);

    config(['rendimiento.medir_peticiones' => true, 'rendimiento.muestreo' => 0.0]);

    $this->getJson('/v1/paymentMethods');

    expect(lineasDeLatencia($log))->toBe([]);

    @unlink($log);
});

it('calcula el percentil por rango, sin interpolar y sin salirse del array', function () {
    $diez = [1.0, 2.0, 3.0, 4.0, 5.0, 6.0, 7.0, 8.0, 9.0, 10.0];

    expect(PercentilesDeLatencia::percentil($diez, 50))->toBe(5.0);
    expect(PercentilesDeLatencia::percentil($diez, 95))->toBe(10.0);
    expect(PercentilesDeLatencia::percentil($diez, 100))->toBe(10.0);

    expect(PercentilesDeLatencia::percentil($diez, 0))->toBe(1.0);

    expect(PercentilesDeLatencia::percentil([9.0, 1.0, 5.0], 50))->toBe(5.0);
    expect(PercentilesDeLatencia::percentil([42.0], 99))->toBe(42.0);

    expect(fn () => PercentilesDeLatencia::percentil([], 50))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => PercentilesDeLatencia::percentil($diez, 101))
        ->toThrow(InvalidArgumentException::class);
});

it('deja en blanco los percentiles de una ruta con pocas muestras', function () {
    $lineas = [];

    for ($i = 1; $i <= 30; $i++) {
        $lineas[] = ['ruta' => 'v1/mucha', 'verbo' => 'GET', 'estado' => 200,
            'ms' => (float) $i, 'consultas' => 3, 'ms_base' => 1.0];
    }

    for ($i = 1; $i <= 4; $i++) {
        $lineas[] = ['ruta' => 'v1/poca', 'verbo' => 'GET', 'estado' => 200,
            'ms' => 900.0, 'consultas' => 50, 'ms_base' => 800.0];
    }

    $resumen = collect(PercentilesDeLatencia::porRuta($lineas, 20))->keyBy('ruta');

    expect($resumen['v1/mucha']['n'])->toBe(30);
    expect($resumen['v1/mucha']['p95'])->not->toBeNull();

    expect($resumen['v1/poca']['p50'])->toBeNull();
    expect($resumen['v1/poca']['p99'])->toBeNull();
    expect($resumen['v1/poca']['max'])->toBe(900.0);

    expect(array_column(PercentilesDeLatencia::porRuta($lineas, 20), 'ruta'))
        ->toBe(['v1/mucha', 'v1/poca']);
});

it('se salta una linea cortada por la rotacion sin tumbar el informe', function () {
    $ruta = storage_path('logs/prueba-latencia-roto-'.uniqid().'.log');

    file_put_contents($ruta, implode("\n", [
        '[2026-11-10 09:00:00] production.INFO: peticion {"ruta":"v1/a","verbo":"GET","estado":200,"ms":10,"consultas":2,"ms_base":1}',
        '[2026-11-10 09:00:01] production.INFO: peticion {"ruta":"v1/b","verbo":"GE',
        '[2026-11-10 09:00:02] production.ERROR: algo sin JSON',
        '[2026-11-10 09:00:03] production.INFO: peticion {"ruta":"v1/c","verbo":"GET","estado":500,"ms":20,"consultas":1,"ms_base":2}',
        '',
    ]));

    $lineas = PercentilesDeLatencia::leer($ruta);

    expect($lineas)->toHaveCount(2);
    expect(array_column($lineas, 'ruta'))->toBe(['v1/a', 'v1/c']);

    @unlink($ruta);
});
