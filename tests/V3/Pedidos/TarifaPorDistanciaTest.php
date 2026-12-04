<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\TarifaPorDistancia;

// Escala pactada: la base hasta 1,5 km y un escalón entero por km siguiente, redondeando arriba.
function tarifasPorDistancia(): TarifaPorDistancia
{
    return app(TarifaPorDistancia::class);
}

test('dentro del radio base se cobra la tarifa base', function () {
    expect(tarifasPorDistancia()->paraDistancia(0.4))->toBe(2000.0);
    expect(tarifasPorDistancia()->paraDistancia(1.5))->toBe(2000.0);
});

test('pasado el radio base sube un escalon entero', function () {
    expect(tarifasPorDistancia()->paraDistancia(1.51))->toBe(3000.0);
    expect(tarifasPorDistancia()->paraDistancia(2.5))->toBe(3000.0);
});

test('cada kilometro siguiente suma otro escalon', function () {
    expect(tarifasPorDistancia()->paraDistancia(2.6))->toBe(4000.0);
    expect(tarifasPorDistancia()->paraDistancia(3.5))->toBe(4000.0);
    expect(tarifasPorDistancia()->paraDistancia(5.0))->toBe(6000.0);
});

test('sin coordenadas se cobra la base, no un recargo inventado', function () {
    expect(tarifasPorDistancia()->paraDistancia(null))->toBe(2000.0);
    expect(tarifasPorDistancia()->kilometros(null, null, 10.9, -74.8))->toBeNull();
});

test('la escala se mueve desde el panel, sin tocar codigo', function () {
    Ajustes::guardar([
        'operacion.radio_base_km' => 2.0,
        'operacion.paso_precio' => 500,
    ], null);

    expect(tarifasPorDistancia()->paraDistancia(1.9))->toBe(2000.0);
    expect(tarifasPorDistancia()->paraDistancia(2.1))->toBe(2500.0);
});

test('mide la distancia real entre dos puntos', function () {
    $km = tarifasPorDistancia()->kilometros(10.9878, -74.7889, 10.9962, -74.8070);

    expect($km)->toBeGreaterThan(2.0);
    expect($km)->toBeLessThan(2.4);
});

test('el radio maximo dice hasta donde reparte una tienda', function () {
    Ajustes::guardar(['operacion.radio_maximo_km' => 6.0], null);

    expect(tarifasPorDistancia()->reparteHasta(5.9))->toBeTrue();
    expect(tarifasPorDistancia()->reparteHasta(6.1))->toBeFalse();

    Ajustes::guardar(['operacion.radio_maximo_km' => 0], null);
    expect(tarifasPorDistancia()->reparteHasta(80.0))->toBeTrue();
    expect(tarifasPorDistancia()->reparteHasta(null))->toBeTrue();
});
