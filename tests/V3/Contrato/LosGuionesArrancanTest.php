<?php

declare(strict_types=1);

// Un use debajo del arranque pasa php -l y revienta al correr: ya pasó en tres guiones.
it('en los guiones de scripts, los use van antes del arranque', function () {
    $malos = [];
    $revisados = 0;

    foreach (glob(base_path('scripts/*.php')) ?: [] as $ruta) {
        $lineas = file($ruta, FILE_IGNORE_NEW_LINES) ?: [];

        // La línea del arranque: es la que revienta.
        $arranque = null;

        foreach ($lineas as $i => $linea) {
            if (str_contains($linea, '->make(') && str_contains($linea, 'Kernel::class')) {
                $arranque = $i;
                break;
            }
        }

        if ($arranque === null) {
            // No arranca Laravel: no le aplica.
            continue;
        }

        $revisados++;

        foreach ($lineas as $i => $linea) {
            if (preg_match('/^use [A-Z]/', $linea) && $i > $arranque) {
                $malos[] = basename($ruta).': «'.trim($linea).'» está en la línea '
                    .($i + 1).', debajo del arranque (línea '.($arranque + 1).')';
            }
        }
    }

    // Control: con un glob roto, $malos sale vacío sin haber mirado nada.
    expect($revisados)->toBeGreaterThanOrEqual(3);

    expect($malos)->toBe([]);
});

it('la prueba de arriba encuentra el orden mal cuando lo hay', function () {
    // Control: la forma que estuvo rota tres veces tiene que salir señalada.
    $falso = sys_get_temp_dir().'/guion_'.uniqid().'.php';

    file_put_contents($falso, implode("\n", [
        '<?php',
        '',
        "require 'vendor/autoload.php';",
        '',
        '$app->make(Kernel::class)->bootstrap();',
        '',
        'use Illuminate\Contracts\Console\Kernel;',
        '',
    ]));

    $lineas = file($falso, FILE_IGNORE_NEW_LINES) ?: [];
    @unlink($falso);

    $arranque = null;

    foreach ($lineas as $i => $linea) {
        if (str_contains($linea, '->make(') && str_contains($linea, 'Kernel::class')) {
            $arranque = $i;
            break;
        }
    }

    expect($arranque)->not->toBeNull();

    $malos = [];

    foreach ($lineas as $i => $linea) {
        if (preg_match('/^use [A-Z]/', $linea) && $i > $arranque) {
            $malos[] = trim($linea);
        }
    }

    expect($malos)->toHaveCount(1);
});
