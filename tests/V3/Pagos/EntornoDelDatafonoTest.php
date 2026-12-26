<?php

declare(strict_types=1);

// El datáfono se prueba en sandbox sin pasar a prueba los pagos en línea de la app.

function configDeBoldCon(array $env): array
{
    $antes = [];
    foreach ($env as $k => $v) {
        $antes[$k] = getenv($k);
        $v === null ? putenv($k) : putenv("{$k}={$v}");
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
        if ($v === null) {
            unset($_ENV[$k], $_SERVER[$k]);
        }
    }
    $config = require base_path('config/services.php');
    foreach ($antes as $k => $v) {
        $v === false ? putenv($k) : putenv("{$k}={$v}");
        unset($_ENV[$k], $_SERVER[$k]);
    }

    return $config['bold'];
}

it('con BOLD_DATAFONO_ENTORNO=prueba el datáfono usa su llave de prueba y el resto sigue en producción', function () {
    $bold = configDeBoldCon([
        'BOLD_ENTORNO' => 'produccion', 'BOLD_DATAFONO_ENTORNO' => 'prueba',
        'BOLD_DATAFONO_KEY_PRUEBA' => 'llave-prueba', 'BOLD_DATAFONO_KEY_PRODUCCION' => 'llave-real',
    ]);

    expect($bold['entorno'])->toBe('produccion')
        ->and($bold['datafono_entorno'])->toBe('prueba')
        ->and($bold['datafono_key'])->toBe('llave-prueba');
});

it('sin BOLD_DATAFONO_ENTORNO el datáfono sigue al entorno de Bold', function () {
    $bold = configDeBoldCon([
        'BOLD_ENTORNO' => 'produccion', 'BOLD_DATAFONO_ENTORNO' => null,
        'BOLD_DATAFONO_KEY_PRUEBA' => 'llave-prueba', 'BOLD_DATAFONO_KEY_PRODUCCION' => 'llave-real',
    ]);

    expect($bold['datafono_entorno'])->toBe('produccion')
        ->and($bold['datafono_key'])->toBe('llave-real');
});

it('vacía, la variable del datáfono también sigue al entorno de Bold', function () {
    $bold = configDeBoldCon([
        'BOLD_ENTORNO' => 'prueba', 'BOLD_DATAFONO_ENTORNO' => '',
        'BOLD_DATAFONO_KEY_PRUEBA' => 'llave-prueba', 'BOLD_DATAFONO_KEY_PRODUCCION' => 'llave-real',
    ]);

    expect($bold['datafono_entorno'])->toBe('prueba')->and($bold['datafono_key'])->toBe('llave-prueba');
});
