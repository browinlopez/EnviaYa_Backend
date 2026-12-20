<?php

declare(strict_types=1);

use App\Models\Area;
use App\Models\Payment\PaymentIntent;
use App\Services\Ajustes;
use App\Services\ConfirmacionDePago;
use App\Support\ComisionDeBold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Bold no informa su comisión: se estima con la tarifa del panel y se congela en cada pago al cobrarse.
beforeEach(function () {
    Ajustes::olvidar();
    Bold::falso();
});

afterEach(fn () => Ajustes::olvidar());

function tarifaDeBold(string $medio, float $porcentaje, int $fijo, float $iva = 0.0): void
{
    Ajustes::guardar([
        "pasarela.bold_{$medio}_porcentaje" => $porcentaje,
        "pasarela.bold_{$medio}_fijo" => $fijo,
        'pasarela.bold_iva' => $iva,
    ], null);
}

function comisionDelPago(int $venta): float
{
    return (float) DB::table('payments')->where('sale_id', $venta)->where('status', 'succeeded')->value('gateway_fee');
}

it('estima porcentaje más valor fijo, con el IVA encima, y nada para lo que no pasa por Bold', function () {
    tarifaDeBold('nequi', 0.015, 800);
    tarifaDeBold('tarjeta', 0.0299, 900, 0.19);

    expect(ComisionDeBold::estimar(2, 50000))->toBe(round((50000 * 0.0299 + 900) * 1.19, 2))
        ->and(ComisionDeBold::estimar(6, 20000))->toBe(round((20000 * 0.015 + 800) * 1.19, 2))
        ->and(ComisionDeBold::estimar(1, 50000))->toBe(0.0)
        ->and(ComisionDeBold::estimar(2, 0))->toBe(0.0);
});

it('sin tarifa puesta, el QR estima con el 2,89 % de siempre y los demás medios en 0', function () {
    expect(ComisionDeBold::estimar(5, 10000))->toBe(289.0)
        ->and(ComisionDeBold::estimar(2, 10000))->toBe(0.0)
        ->and(ComisionDeBold::estimar(4, 10000))->toBe(0.0);
});

it('nunca estima más que el pago', function () {
    tarifaDeBold('pse', 0.0, 5000);

    expect(ComisionDeBold::estimar(4, 3000))->toBe(3000.0);
});

it('el pedido pagado con tarjeta guarda la comisión al cobrarse, y cambiar la tarifa después no la reescribe', function () {
    tarifaDeBold('tarjeta', 0.03, 300);
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']])
        ->assertCreated()->json('order.order_id');
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($id))->assertOk();
    expect(comisionDelPago($id))->toBe(round($total * 0.03 + 300, 2));

    tarifaDeBold('tarjeta', 0.05, 0);
    expect(comisionDelPago($id))->toBe(round($total * 0.03 + 300, 2));
});

it('el QR de la puerta guarda su comisión y no le cambia a la tienda lo que le queda', function () {
    tarifaDeBold('qr', 0.02, 0);
    $e = Pedidos::armar();
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc']]])]);
    $id = Flota::aceptado($e, 2);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();
    $intento = PaymentIntent::where('sale_id', $id)->firstOrFail();

    app(ConfirmacionDePago::class)->aplicar($intento, ['status' => 'APPROVED', 'transaction_id' => 'TX-Q',
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP']]);
    Flota::entregar($e, $id, $e->domi);

    expect(comisionDelPago($id))->toBe(round((float) $intento->amount * 0.02, 2));

    // Lo que la tienda ve como comisión del periodo sigue siendo solo la de la plataforma en los pedidos.
    Sanctum::actingAs($e->dueno);
    $plataforma = (float) DB::table('sales')->where('id', $id)->value('platform_fee');
    expect((float) $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk()->json('comision'))->toBe($plataforma);
});

it('el administrador ve la comisión por pago y el total del periodo, marcados como estimados', function () {
    tarifaDeBold('nequi', 0.01, 500);
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 6, 'payment_method' => ['phone' => '3001234567']])
        ->assertCreated()->json('order.order_id');
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($id))->assertOk();
    $comision = comisionDelPago($id);

    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_GESTOR]));
    $r = $this->getJson('/v1/admin/payments?per_page=100')->assertOk();
    $fila = collect($r->json('data'))->firstWhere('orderSales_id', $id);

    expect($comision)->toBeGreaterThan(0.0)
        ->and((float) $fila['gateway_fee'])->toBe($comision)
        ->and((bool) $fila['gateway_fee_estimada'])->toBeTrue()
        ->and((float) $r->json('summary.comisionBold'))->toBe($comision)
        ->and($r->json('summary.comisionBoldEstimada'))->toBeTrue();
});

it('la tarifa se edita desde Ajustes del panel, en su propio grupo', function () {
    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_GESTOR]));
    $grupo = collect($this->getJson('/v1/admin/settings')->assertOk()->json('groups'))->firstWhere('key', 'pasarela');

    expect(collect($grupo['settings'])->pluck('key')->all())->toContain('pasarela.bold_qr_porcentaje', 'pasarela.bold_tarjeta_fijo', 'pasarela.bold_iva');
});
