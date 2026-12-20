<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function ventaConQr(int $productoId): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => 2]],
        'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()]);
}

it('el QR del mostrador espera sin tocar el kardex; cuando Bold cobra, descuenta, cobra con comisión y cierra', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);

    $r = ventaConQr($arroz->product_id)->assertCreated()
        ->assertJsonPath('data.estado_pago', 'esperando')->assertJsonPath('data.forma_de_pago', 'qr');
    $id = (int) $r->json('data.venta_id');
    $ref = Bold::referencia($id);
    expect($ref)->toStartWith('MOS-'.$id.'-')
        ->and($r->json('data.qr_payload'))->toBe('QR-'.$ref)->and($r->json('data.qr_expira_at'))->not->toBeNull()
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);

    Bold::$estado = 'PROCESSING';
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'esperando');

    Bold::$estado = 'APPROVED';
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()
        ->assertJsonPath('data.estado_pago', 'pagada')->assertJsonPath('data.qr_payload', null);

    $pago = DB::table('payments')->where('sale_id', $id)->first();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('completed')
        ->and($pago->status)->toBe('succeeded')->and($pago->payment_method_id)->toBe(5)
        ->and((float) $pago->gateway_fee)->toBe(round(7000 * (float) config('operacion.comision_qr', 0.0289), 2))
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(8.0);

    // Ya pagó: no se cancela; el aviso de Bold que llega tarde tampoco cobra otra vez.
    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(409);
    Bold::avisar($ref)->assertOk()->assertJsonPath('resultado', 'cobrado');
    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1);
});

it('el QR que nadie pagó se cancela y no cuenta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = (int) ventaConQr($arroz->product_id)->assertCreated()->json('data.venta_id');

    Bold::$estado = 'PROCESSING';
    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('payment_intents')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);
    $this->getJson('/v1/negocio/ventas-mostrador')->assertOk()->assertJsonPath('data.total', 0);

    // Si Bold lo cobra después, no se captura: queda para devolver a mano.
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'sin_cobro');
    expect(DB::table('payment_events')->value('processing_error'))->toContain('devolver a mano');
});

it('el QR que el banco rechazó se cancela sin decir que ya pagó', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = (int) ventaConQr($arroz->product_id)->assertCreated()->json('data.venta_id');

    // El banco lo rechaza (o vence): Bold avisa y la venta queda anulada antes de que el tendero cancele.
    Bold::$estado = 'REJECTED';
    Bold::avisar(Bold::referencia($id), 'SALE_REJECTED')->assertOk()->assertJsonPath('resultado', 'rechazado');
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'rechazada');

    // Con 409 «Ya pagó» el panel mostraba «¡Vendido!» y el tendero entregaba sin cobrar.
    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.estado_pago', 'rechazada');
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('failed')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);
    $this->getJson('/v1/negocio/ventas-mostrador')->assertOk()->assertJsonPath('data.total', 0);
});

it('cancelar dos veces el mismo QR no falla ni dice que pagó', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = (int) ventaConQr($arroz->product_id)->assertCreated()->json('data.venta_id');

    Bold::$estado = 'PROCESSING';
    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('data.estado_pago', 'cancelada');
});

it('una tienda no ve, no consulta ni devuelve los pagos de otra', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk();
    [$otroDueno] = Tiendas::conDueno();

    Sanctum::actingAs($otroDueno);
    $this->getJson('/v1/bold/status/'.Bold::referencia($id))->assertNotFound();
    $this->getJson('/v1/payment/status?referenceId='.$id)->assertNotFound();
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'No es mío'])->assertNotFound();
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertForbidden();
    expect(DB::table('payment_refunds')->count())->toBe(0)
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded');

    // Su propia tienda sí lo consulta.
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/bold/status/'.Bold::referencia($id))->assertOk()->assertJsonPath('payment_status', 'APPROVED');
});

it('los reportes de la tienda solo cuentan lo cobrado', function () {
    $e = Pedidos::armar();
    $pendiente = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $pendiente, 2)->assertOk();
    $cobrado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $cobrado, 2)->assertOk();
    $e->mover($e->dueno, $cobrado, 4, ['pin' => PinDeEntrega::de($cobrado)])->assertOk();
    $sinPagar = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], ['methods_id' => 5])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/ingresos?business_id='.$e->negocio->id)->assertOk()
        ->assertJsonPath('hoy', 7000)->assertJsonPath('por_medio_hoy.0.total', 7000);
    $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk()->assertJsonPath('ventas_app', 7000);
    expect(DB::table('payments')->whereIn('sale_id', [$pendiente, $sinPagar])->where('status', 'succeeded')->count())->toBe(0);
});
