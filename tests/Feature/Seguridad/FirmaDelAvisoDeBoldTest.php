<?php

use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

// Un HMAC con llave vacía lo calcula cualquiera: sin llave solo pasa el sandbox declarado a mano.

function avisoDeBoldConFirma(?string $llave, string $id = 'notif-firma'): TestResponse
{
    $cuerpo = (string) json_encode(['id' => $id, 'type' => 'SALE_APPROVED', 'subject' => 'TX-NADIE']);
    $cabeceras = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

    if ($llave !== null) {
        $cabeceras['HTTP_X_BOLD_SIGNATURE'] = hash_hmac('sha256', base64_encode($cuerpo), $llave);
    }

    return test()->call('POST', '/v1/webhooks/bold', [], [], [], $cabeceras, $cuerpo);
}

beforeEach(function () {
    config([
        'services.bold.entorno' => 'prueba',
        'services.bold.webhook_secret' => '',
        'services.bold.modo_pruebas' => false,
    ]);
});

it('sin llave secreta y sin modo pruebas se rechaza todo, firmado o no', function () {
    Log::spy();

    avisoDeBoldConFirma(null, 'sin-firma')->assertStatus(400);
    avisoDeBoldConFirma('', 'llave-vacia')->assertStatus(400);
    avisoDeBoldConFirma('llave-de-otro', 'llave-ajena')->assertStatus(400);

    Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, 'falta la llave secreta'));
});

it('BOLD_ENTORNO sin poner tampoco abre la puerta', function () {
    config(['services.bold.entorno' => null]);

    avisoDeBoldConFirma('')->assertStatus(400);
});

it('con modo pruebas se acepta la llave vacía, y queda un aviso en el registro', function () {
    Log::spy();
    config(['services.bold.modo_pruebas' => true]);

    avisoDeBoldConFirma('')->assertOk();

    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'BOLD_MODO_PRUEBAS'));
});

it('con modo pruebas una firma de otra llave sigue sin pasar', function () {
    config(['services.bold.modo_pruebas' => true]);

    avisoDeBoldConFirma('llave-de-otro')->assertStatus(400);
});

it('el modo pruebas no vale con BOLD_ENTORNO=produccion', function () {
    config(['services.bold.entorno' => 'produccion', 'services.bold.modo_pruebas' => true]);

    avisoDeBoldConFirma('')->assertStatus(400);
});

it('la configuración ignora BOLD_MODO_PRUEBAS en producción y lo apaga si falta', function () {
    $leer = function (array $entorno): bool {
        foreach ($entorno as $k => $v) {
            $_ENV[$k] = $_SERVER[$k] = $v;
        }
        $config = require config_path('services.php');
        foreach (array_keys($entorno) as $k) {
            unset($_ENV[$k], $_SERVER[$k]);
        }

        return $config['bold']['modo_pruebas'];
    };

    expect($leer(['BOLD_ENTORNO' => 'produccion', 'BOLD_MODO_PRUEBAS' => 'true']))->toBeFalse()
        ->and($leer(['BOLD_ENTORNO' => 'prueba']))->toBeFalse()
        ->and($leer(['BOLD_ENTORNO' => 'prueba', 'BOLD_MODO_PRUEBAS' => 'true']))->toBeTrue();
});

it('con la llave secreta una firma válida pasa sin modo pruebas', function () {
    config(['services.bold.webhook_secret' => 'secreto-de-prueba']);

    avisoDeBoldConFirma('secreto-de-prueba')->assertOk();
    avisoDeBoldConFirma('', 'vacia-con-llave')->assertStatus(400);
});

it('sin BOLD_ENTORNO, vacía o mal escrita, Bold va en producción', function (?string $entorno) {
    $antes = [$_ENV['BOLD_ENTORNO'] ?? null, $_SERVER['BOLD_ENTORNO'] ?? null, getenv('BOLD_ENTORNO')];
    unset($_ENV['BOLD_ENTORNO'], $_SERVER['BOLD_ENTORNO']);
    putenv('BOLD_ENTORNO');
    if ($entorno !== null) {
        $_ENV['BOLD_ENTORNO'] = $_SERVER['BOLD_ENTORNO'] = $entorno;
        putenv("BOLD_ENTORNO={$entorno}");
    }

    try {
        $bold = (require config_path('services.php'))['bold'];
    } finally {
        unset($_ENV['BOLD_ENTORNO'], $_SERVER['BOLD_ENTORNO']);
        putenv('BOLD_ENTORNO');
        $antes[0] === null ?: $_ENV['BOLD_ENTORNO'] = $antes[0];
        $antes[1] === null ?: $_SERVER['BOLD_ENTORNO'] = $antes[1];
        $antes[2] === false ?: putenv('BOLD_ENTORNO='.$antes[2]);
    }

    expect($bold['entorno'])->toBe($entorno === 'prueba' ? 'prueba' : 'produccion');
})->with(['sin la variable' => [null], 'vacía' => [''], 'mal escrita' => ['pruebas'], 'Prueba' => ['Prueba'],
    'producción' => ['produccion'], 'prueba' => ['prueba']]);
