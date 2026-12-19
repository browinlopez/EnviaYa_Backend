<?php

declare(strict_types=1);

use App\Models\Payment\PaymentIntent;
use App\Services\ConfirmacionDePago;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

function enCaminoEnEfectivo(Pedidos $e): int
{
    Bold::falso();
    config(['services.rutas.proveedor' => 'osrm', 'services.rutas.osrm_url' => 'https://osrm.test']);
    Http::fake(['osrm.test/*' => Http::response(['routes' => [['geometry' => 'abc']]])]);
    $id = Flota::aceptado($e, 2);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();

    return $id;
}

it('el domiciliario cambia el efectivo por un QR y la entrega se cierra sin recaudo cuando Bold aprueba', function () {
    $e = Pedidos::armar();
    $id = enCaminoEnEfectivo($e);

    Flota::como($e->domi);
    $qr = $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();
    expect($qr->json('qr_payload'))->not->toBeNull()
        ->and(DB::table('payments')->where('sale_id', $id)->where('payment_method_id', 1)->value('status'))->toBe('cancelled');

    // Pedirlo otra vez devuelve el mismo QR: nunca dos cobros vivos.
    expect($this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated()->json('qr_payload'))
        ->toBe($qr->json('qr_payload'));

    $intento = PaymentIntent::where('sale_id', $id)->firstOrFail();
    expect($intento->provider_reference)->toStartWith('DOM-');
    app(ConfirmacionDePago::class)->aplicar($intento, [
        'status' => 'APPROVED', 'transaction_id' => 'TX-1',
        'amount' => ['total_amount' => (float) $intento->amount, 'currency' => 'COP (Colombian Pesos)'],
    ]);

    $this->getJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertOk()->assertJsonPath('paid', true);
    Flota::entregar($e, $id, $e->domi);

    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0)
        ->and(Pedidos::enLaV3($id)->status)->toBe('completed');
});

it('si el cliente no puede pagar con QR, vuelve a efectivo y se cobra en la puerta', function () {
    $e = Pedidos::armar();
    $id = enCaminoEnEfectivo($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertCreated();
    $this->deleteJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertOk()->assertJsonPath('payment_method_id', 1);

    Flota::entregar($e, $id, $e->domi);
    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(1);
});

it('solo el domiciliario de la entrega puede cambiar el cobro', function () {
    $e = Pedidos::armar();
    $id = enCaminoEnEfectivo($e);

    Flota::como($e->vecino);
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertNotFound();
});
