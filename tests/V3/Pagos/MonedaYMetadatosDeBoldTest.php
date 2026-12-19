<?php

declare(strict_types=1);

use App\Support\Espera;
use App\Support\Moneda;

it('la moneda de Bold se compara por sus tres letras', function (string $entra, string $sale) {
    expect(Moneda::codigo($entra))->toBe($sale);
})->with([
    ['COP (Colombian Pesos)', 'COP'],
    ['cop', 'COP'],
    ['COP', 'COP'],
    ['USD (US Dollar)', 'USD'],
]);

it('la espera se dice en segundos o minutos', function (int $segundos, string $texto) {
    expect(Espera::texto($segundos))->toBe($texto);
})->with([[1, '1 segundo'], [45, '45 segundos'], [60, '1 minuto'], [61, '2 minutos']]);
