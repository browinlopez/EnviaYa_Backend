<?php

// Con un solo origen la librería responde ese a todos: ya bloqueó la web pública en producción.

function corsCon(array $entorno): array
{
    foreach ($entorno as $k => $v) {
        $_ENV[$k] = $v;
        $_SERVER[$k] = $v;
        putenv("{$k}={$v}");
    }

    $config = require base_path('config/cors.php');

    foreach (array_keys($entorno) as $k) {
        unset($_ENV[$k], $_SERVER[$k]);
        putenv($k);
    }

    return $config;
}

test('el panel de aliados esta autorizado por su propia variable', function () {
    // Con solo el comodín, definir CORS_ALLOWED_ORIGIN_PATTERNS dejaría fuera el panel de aliados.
    $cors = corsCon([
        'SITIO_URL' => 'https://dominio-anterior.example',
        'PANEL_URL' => 'https://panel.dominio-anterior.example',
        'ALIADOS_URL' => 'https://aliados.dominio-anterior.example',
        'APP_URL' => 'https://api.dominio-anterior.example',
        'CORS_ALLOWED_ORIGIN_PATTERNS' => '#^https://nada\.example$#',
    ]);

    expect($cors['allowed_origins'])->toContain('https://aliados.dominio-anterior.example')
        ->and($cors['allowed_origins'])->toContain('https://panel.dominio-anterior.example')
        ->and($cors['allowed_origins'])->toContain('https://dominio-anterior.example');
});

test('nunca queda un solo origen permitido', function () {
    $cors = corsCon([
        'CORS_ALLOWED_ORIGINS' => 'https://panel.dominio-anterior.example',
        'SITIO_URL' => 'https://dominio-anterior.example',
        'PANEL_URL' => 'https://panel.dominio-anterior.example',
        'ALIADOS_URL' => 'https://aliados.dominio-anterior.example',
        'APP_URL' => 'https://api.dominio-anterior.example',
    ]);

    expect(count($cors['allowed_origins']))->toBeGreaterThan(1);
});

test('los puertos de desarrollo incluyen el de aliados', function () {
    $cors = corsCon(['CORS_ALLOWED_ORIGINS' => '']);

    expect($cors['allowed_origins'])->toContain('http://localhost:5177')
        ->and($cors['allowed_origins'])->toContain('http://localhost:5174');
});

test('el resto de internet sigue fuera', function () {
    $cors = corsCon([
        'SITIO_URL' => 'https://dominio-anterior.example',
        'ALIADOS_URL' => 'https://aliados.dominio-anterior.example',
    ]);

    // Con credenciales, un origen ajeno autorizado llamaría con la sesión de quien lo visite.
    expect($cors['allowed_origins'])->not->toContain('https://vecipaya.com')
        ->and($cors['allowed_origins'])->not->toContain('*');

    $patron = $cors['allowed_origins_patterns'][0] ?? null;

    expect($patron)->not->toBeNull()
        ->and((bool) preg_match($patron, 'https://aliados.dominio-anterior.example'))->toBeTrue()
        ->and((bool) preg_match($patron, 'https://algo.dokploy.app'))->toBeFalse()
        ->and((bool) preg_match($patron, 'http://aliados.dominio-anterior.example'))->toBeFalse(); // sin HTTPS
});

function algunPatronAcepta(array $cors, string $origen): bool
{
    foreach ($cors['allowed_origins_patterns'] as $patron) {
        if (preg_match($patron, $origen)) {
            return true;
        }
    }

    return false;
}

test('vecipaya.com entra aunque el entorno siga diciendo dominio-anterior.example', function () {
    // La mudanza de dominio no puede depender de que alguien cambie SITIO_URL a tiempo.
    $cors = corsCon(['SITIO_URL' => 'https://dominio-anterior.example']);

    foreach (['https://admin.vecipaya.com', 'https://aliados.vecipaya.com', 'https://vecipaya.com', 'https://www.vecipaya.com'] as $origen) {
        expect(algunPatronAcepta($cors, $origen))->toBeTrue("{$origen} debería entrar");
    }

    expect(algunPatronAcepta($cors, 'https://admin.dominio-anterior.example'))->toBeTrue();
});

test('el dominio fijo no abre nada que se le parezca', function () {
    // Un patrón mal anclado entregaría la sesión a `vecipaya.com.otro.com`.
    $cors = corsCon(['SITIO_URL' => 'https://dominio-anterior.example']);

    foreach ([
        'https://vecipaya.com.malicioso.example',
        'https://malvecipaya.com',
        'http://admin.vecipaya.com',
        'https://vecipaya.co',
    ] as $origen) {
        expect(algunPatronAcepta($cors, $origen))->toBeFalse("{$origen} NO debería entrar");
    }
});
