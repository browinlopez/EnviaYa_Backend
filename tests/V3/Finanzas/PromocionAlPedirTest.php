<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

/** @param array<string, mixed> $datos */
function promocionDe(Pedidos $e, array $datos): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/promociones', $datos + ['texto' => 'Promo de prueba', 'hasta' => 'semana'])
        ->assertCreated()->json('promocion.promotion_id');
}

function descuentoDe(int $venta): float
{
    return (float) DB::table('sales')->where('id', $venta)->value('discount');
}

function pedirArroz(Pedidos $e, int $cuantos, array $extra = []): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $cuantos)], $extra)->assertCreated()->json('order.order_id');
}

it('dos promociones sobre el mismo producto no se suman: gana la mejor', function () {
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 10, 'productos' => [$e->arroz->product_id]]);
    $mejor = promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 30, 'productos' => [$e->arroz->product_id]]);

    $id = pedirArroz($e, 2);

    // Al 100: 3.500 al 30 % = 2.450 → 2.500 (la mitad sube), −1.000 por unidad.
    expect(descuentoDe($id))->toBe(2000.0)
        ->and(DB::table('sale_discounts')->where('sale_id', $id)->pluck('promotion_id')->all())->toBe([$mejor]);
});

it('la promoción de otro producto no toca este', function () {
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 50, 'productos' => [$e->queso->product_id]]);

    expect(descuentoDe(pedirArroz($e, 2)))->toBe(0.0);
});

it('la promoción programada para mañana todavía no rebaja', function () {
    $e = Pedidos::armar();
    $id = promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 20]);
    DB::table('promotions')->where('id', $id)->update(['start_date' => now()->addDay()->toDateString()]);

    expect(descuentoDe(pedirArroz($e, 2)))->toBe(0.0);
});

it('el descuento nunca pasa del subtotal, aunque se junten cupón y promoción', function () {
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 50]);
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/marketing/coupons', [
        'code' => 'TODO', 'type' => 'percent', 'value' => 100,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();

    $id = pedirArroz($e, 2, ['coupon_code' => 'TODO']);
    $venta = DB::table('sales')->where('id', $id)->first();

    expect((float) $venta->discount)->toBe((float) $venta->subtotal)
        ->and((float) $venta->total)->toBe((float) $venta->delivery_fee)
        ->and((float) DB::table('sale_discounts')->where('sale_id', $id)->sum('amount'))->toBe((float) $venta->subtotal);
});

it('la comisión se cobra sobre el subtotal ya descontado por la promoción', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 20]);

    $venta = DB::table('sales')->where('id', pedirArroz($e, 2))->first();

    expect((float) $venta->discount)->toBe(1400.0)
        ->and((float) $venta->platform_fee)->toBe(round((7000 - 1400) * 0.03, 2));
});

it('el descuento queda congelado en el pedido aunque la promoción cambie', function () {
    $e = Pedidos::armar();
    $promo = promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 20]);
    $id = pedirArroz($e, 2);

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/promociones/{$promo}", ['texto' => 'Ahora más', 'tipo' => 'porcentaje', 'porcentaje' => 50])
        ->assertOk();

    expect(descuentoDe($id))->toBe(1400.0)
        ->and((float) DB::table('sale_discounts')->where('sale_id', $id)->value('amount'))->toBe(1400.0);
});

it('cancelar dos veces devuelve el uso una sola vez', function () {
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 20, 'max_usos' => 3]);
    pedirArroz($e, 1);
    $id = pedirArroz($e, 1);

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertOk();
    $this->putJson("/v1/orders/{$id}/cancel")->assertStatus(422);

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 1);
});

it('el reintento del mismo pedido con su clave no gasta dos usos', function () {
    $e = Pedidos::armar();
    promocionDe($e, ['tipo' => 'porcentaje', 'porcentaje' => 20, 'max_usos' => 3]);
    $clave = ['Idempotency-Key' => (string) Str::uuid()];

    $uno = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [], $clave)->assertCreated()->json('order.order_id');
    $dos = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [], $clave)->assertCreated()->json('order.order_id');

    expect($dos)->toBe($uno);
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 1);
});
