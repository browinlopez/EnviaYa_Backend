<?php

declare(strict_types=1);

// Sin BOLD_ENTORNO no hay sandbox: olvidar la variable no puede abrir el modo pruebas.

/** @return array<string, mixed> la sección `bold` de config/services.php con ese valor */
function boldCon(?string $entorno): array
{
    $antes = [$_ENV['BOLD_ENTORNO'] ?? null, $_SERVER['BOLD_ENTORNO'] ?? null, getenv('BOLD_ENTORNO')];
    unset($_ENV['BOLD_ENTORNO'], $_SERVER['BOLD_ENTORNO']);
    putenv('BOLD_ENTORNO');

    if ($entorno !== null) {
        $_ENV['BOLD_ENTORNO'] = $_SERVER['BOLD_ENTORNO'] = $entorno;
        putenv("BOLD_ENTORNO={$entorno}");
    }

    try {
        return (require config_path('services.php'))['bold'];
    } finally {
        unset($_ENV['BOLD_ENTORNO'], $_SERVER['BOLD_ENTORNO']);
        putenv('BOLD_ENTORNO');
        if ($antes[0] !== null) {
            $_ENV['BOLD_ENTORNO'] = $antes[0];
        }
        if ($antes[1] !== null) {
            $_SERVER['BOLD_ENTORNO'] = $antes[1];
        }
        if ($antes[2] !== false) {
            putenv('BOLD_ENTORNO='.$antes[2]);
        }
    }
}

it('sin BOLD_ENTORNO, o con un valor que no es «prueba», Bold va en producción', function (?string $entorno) {
    expect(boldCon($entorno)['entorno'])->toBe('produccion')
        ->and(boldCon($entorno)['modo_pruebas'])->toBeFalse();
})->with(['sin la variable' => [null], 'vacía' => [''], 'mal escrita' => ['pruebas'], 'producción' => ['produccion']]);

it('el modo de pruebas solo se elige escribiéndolo', function () {
    expect(boldCon('prueba')['entorno'])->toBe('prueba');
});
