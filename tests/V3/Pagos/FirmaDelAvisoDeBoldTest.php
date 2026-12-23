<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Un HMAC con llave vacía lo calcula cualquiera: sin llave solo pasa el sandbox declarado a mano.

function firmaV3(string $referencia, string $llave): string
{
    $cuerpo = (string) json_encode([
        'id' => 'evt-'.$referencia.'-SALE_APPROVED', 'type' => 'SALE_APPROVED', 'subject' => 'TX-'.$referencia,
        'data' => ['metadata' => ['reference' => $referencia]],
    ]);

    return hash_hmac('sha256', base64_encode($cuerpo), $llave);
}

// La medición de latencia escribe en su canal al azar: el espía tiene que contestarle también a él.
function espiarElRegistro(): void
{
    Log::spy()->shouldReceive('channel')->andReturnSelf();
}

function pedidoConQrSinCobrar(): array
{
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');

    return [$id, Bold::referencia($id)];
}

beforeEach(function () {
    Bold::falso();
    config(['services.bold.entorno' => 'prueba', 'services.bold.webhook_secret' => '', 'services.bold.modo_pruebas' => false]);
});

it('sin llave secreta y sin modo pruebas no se guarda ni se cobra nada, firmado o no', function () {
    [$id, $ref] = pedidoConQrSinCobrar();
    espiarElRegistro();

    Bold::avisar($ref, firma: firmaV3($ref, ''))->assertStatus(400);
    Bold::avisar($ref, firma: firmaV3($ref, 'llave-de-otro'))->assertStatus(400);
    $this->call('POST', '/v1/webhooks/bold', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"type":"SALE_APPROVED"}')
        ->assertStatus(400);

    expect(DB::table('payment_events')->count())->toBe(0)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
    Log::shouldHaveReceived('error')->withArgs(fn ($m) => str_contains($m, 'falta la llave secreta'));
});

it('BOLD_ENTORNO sin poner tampoco abre la puerta', function () {
    config(['services.bold.entorno' => null]);
    [, $ref] = pedidoConQrSinCobrar();

    Bold::avisar($ref, firma: firmaV3($ref, ''))->assertStatus(400);
});

it('con modo pruebas se acepta la llave vacía y queda un aviso en el registro', function () {
    config(['services.bold.modo_pruebas' => true]);
    [$id, $ref] = pedidoConQrSinCobrar();
    espiarElRegistro();

    Bold::avisar($ref, firma: firmaV3($ref, ''))->assertOk();

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded');
    Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'BOLD_MODO_PRUEBAS'));
});

it('con modo pruebas una firma de otra llave sigue sin pasar', function () {
    config(['services.bold.modo_pruebas' => true]);
    [$id, $ref] = pedidoConQrSinCobrar();

    Bold::avisar($ref, firma: firmaV3($ref, 'llave-de-otro'))->assertStatus(400);
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
});

it('el modo pruebas no vale con BOLD_ENTORNO=produccion', function () {
    config(['services.bold.entorno' => 'produccion', 'services.bold.modo_pruebas' => true]);
    [, $ref] = pedidoConQrSinCobrar();

    Bold::avisar($ref, firma: firmaV3($ref, ''))->assertStatus(400);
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

it('con la llave secreta una firma válida cobra sin modo pruebas, y la vacía no', function () {
    config(['services.bold.webhook_secret' => Bold::SECRETO]);
    [$id, $ref] = pedidoConQrSinCobrar();

    Bold::avisar($ref, firma: firmaV3($ref, ''))->assertStatus(400);
    Bold::avisar($ref)->assertOk();

    expect(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded');
});
