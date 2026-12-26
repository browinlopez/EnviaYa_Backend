<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Pagos sumaba la caja del Mostrador y el fiado como pasarela: plata que VeciPa'Ya no recibió.

beforeEach(fn () => Bold::falso());

function ventaDelMostrador(Pedidos $e, string $forma): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2]],
        'forma_de_pago' => $forma,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
}

it('Pagos no cuenta el Mostrador en efectivo y sí el cobrado por Bold, sin mandarlo a Órdenes', function () {
    $e = Pedidos::armar();
    $efectivo = ventaDelMostrador($e, 'efectivo');
    $qr = ventaDelMostrador($e, 'qr');
    Bold::$estado = 'APPROVED';
    test()->getJson("/v1/negocio/ventas-mostrador/{$qr}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');
    $montoQr = (float) DB::table('payments')->where('sale_id', $qr)->where('status', 'succeeded')->value('amount');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}")->assertOk();
    $filas = collect($r->json('data'));
    $fila = $filas->firstWhere('orderSales_id', $qr);

    expect($filas->pluck('orderSales_id')->all())->not->toContain($efectivo)
        ->and($fila)->toMatchArray(['provider' => 'bold', 'status' => 'approved', 'es_pedido' => false])
        ->and((float) $r->json('summary.recaudado'))->toBe($montoQr)
        ->and((float) $r->json('summary.pasarela'))->toBe($montoQr)
        ->and((float) $r->json('summary.efectivo'))->toBe(0.0);

    $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}&channel=gateway")
        ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.orderSales_id', $qr);
    $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}&channel=cash")
        ->assertOk()->assertJsonPath('meta.total', 0);
});

it('el fiado sale en Pagos pero no suma en Recaudado ni pasa por pasarela', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}")->assertOk();

    expect(collect($r->json('data'))->firstWhere('orderSales_id', $id))
        ->toMatchArray(['provider' => null, 'status' => 'approved', 'es_pedido' => true])
        ->and((float) $r->json('summary.recaudado'))->toBe(0.0)
        ->and((float) $r->json('summary.pasarela'))->toBe(0.0)
        ->and($r->json('summary.pasarelaN'))->toBe(0);

    $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}&channel=gateway")
        ->assertOk()->assertJsonPath('meta.total', 0);
});
