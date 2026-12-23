<?php

declare(strict_types=1);

use App\Support\Pesos;
use App\Support\Texto;

// La app de hoy solo pinta texto plano: el tachado viaja en los caracteres.
it('tacha cada carácter con U+0336, también tildes, espacios y signos', function () {
    expect(Texto::tachado('Pan ñ $1'))->toBe("P\u{0336}a\u{0336}n\u{0336} \u{0336}ñ\u{0336} \u{0336}$\u{0336}1\u{0336}")
        ->and(Texto::tachado(''))->toBe('')
        ->and(mb_strlen(Texto::tachado('Leche entera')))->toBe(24);
});

it('escribe los montos como en Colombia', function () {
    expect(Pesos::texto(4200))->toBe('$4.200')
        ->and(Pesos::texto(1250000))->toBe('$1.250.000')
        ->and(Pesos::texto(800))->toBe('$800');
});
