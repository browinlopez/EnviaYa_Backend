<?php

use App\Models\Marketing\Coupon;
use Illuminate\Support\Facades\DB;

// La cotización no debe servir para adivinar cupones: los que no sirven responden todos igual.

const CUPON_QUE_NO_SIRVE = 'El cupón no existe o ya no está vigente.';

function cuponVigente(array $extra = []): Coupon
{
    return Coupon::create(array_merge([
        'type' => 'fixed',
        'value' => 2000,
        'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addDay()->toDateString(),
    ], $extra));
}

function cotizarConCupon(array $e, ?string $codigo)
{
    return test()->postJson('/v1/orders/cotizar', [
        'busines_id' => $e['businessId'],
        'address_id' => $e['addressId'],
        'products' => [['product_id' => $e['productId'], 'amount' => 3]],
        'coupon_code' => $codigo,
    ]);
}

test('inexistente, vencido, agotado o de otra tienda cotizan exactamente igual', function () {
    $e = escenarioPedido();
    $otra = DB::table('business')->insertGetId(['name' => 'Otra', 'qualification' => 0, 'state' => 1]);

    cuponVigente(['code' => 'VENCIDO', 'ends_at' => now()->subDays(2)->toDateString(),
        'starts_at' => now()->subDays(9)->toDateString()]);
    // `uses_count` no es asignable en masa: lo mueve solo el canje.
    DB::table('coupons')->where('id', cuponVigente(['code' => 'AGOTADO', 'max_uses' => 1])->id)
        ->update(['uses_count' => 1]);
    cuponVigente(['code' => 'AJENO', 'business_id' => $otra]);

    $respuestas = collect(['NOEXISTE', 'VENCIDO', 'AGOTADO', 'AJENO'])
        ->map(fn ($c) => cotizarConCupon($e, $c))
        ->map(fn ($r) => [$r->status(), $r->json()]);

    expect($respuestas->unique()->count())->toBe(1)
        ->and($respuestas->first())->toBe([422, ['message' => CUPON_QUE_NO_SIRVE]]);
});

test('un cupón que sí aplica a la tienda conserva sus motivos propios', function () {
    $e = escenarioPedido();
    cuponVigente(['code' => 'GRANDE', 'min_order' => 50000]);

    $r = cotizarConCupon($e, 'GRANDE');

    $r->assertStatus(422);
    expect($r->json('message'))->toContain('aplica desde');
});

test('un cupón válido cotiza con su descuento', function () {
    $e = escenarioPedido();
    cuponVigente(['code' => 'BUENO']);

    $r = cotizarConCupon($e, 'BUENO')->assertOk();

    expect((float) $r->json('descuento_cupon'))->toBe(2000.0);
});

test('probar muchos códigos seguidos se frena, también al pedir', function () {
    $e = escenarioPedido();
    cuponVigente(['code' => 'BUENO']);

    foreach (range(1, 10) as $n) {
        cotizarConCupon($e, "PRUEBA{$n}")->assertStatus(422);
    }

    cotizarConCupon($e, 'BUENO')->assertStatus(429);
    $this->postJson('/v1/orders/orders', cuerpoPedido($e, ['coupon_code' => 'BUENO']))
        ->assertStatus(429);
    expect(DB::table('orderssales')->count())->toBe(0);
});

test('cotizar muchas veces con un cupón válido no se frena: el carrito recotiza en cada cambio', function () {
    $e = escenarioPedido();
    cuponVigente(['code' => 'BUENO']);

    foreach (range(1, 25) as $n) {
        cotizarConCupon($e, 'BUENO')->assertOk();
    }
});
