<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// ADR-006 hecho 12: el borrador que espera a Bold aparta el uso; el que falló no cuenta.
beforeEach(fn () => Bold::falso());

afterEach(fn () => Carbon::setTestNow());

function cuponDeUnUso(array $datos): int
{
    Sanctum::actingAs(Personas::con(4));

    return (int) test()->postJson('/v1/admin/marketing/coupons', $datos + [
        'type' => 'percent', 'value' => 10, 'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated()->json('id');
}

function otroVecinoDe(Pedidos $e): Pedidos
{
    $otro = Pedidos::armar();
    $otro->negocio = $e->negocio;

    return $otro;
}

function usosDelCupon(int $id): array
{
    Sanctum::actingAs(Personas::con(4));
    $lista = collect(test()->getJson('/v1/admin/marketing/coupons')->assertOk()->json())->firstWhere('id', $id);

    return [(int) $lista['uses_count'], (int) DB::table('v_coupon_usage')->where('coupon_id', $id)->value('reserved_or_used')];
}

it('mientras Bold no contesta el cupón queda apartado, y si lo rechaza vuelve', function () {
    $e = Pedidos::armar();
    $otro = otroVecinoDe($e);
    $id = cuponDeUnUso(['code' => 'ESPERA', 'max_uses' => 1]);
    $linea = [Pedidos::unidades($e->arroz->product_id, 2)];

    $venta = (int) $e->pedir($linea, ['methods_id' => 5, 'coupon_code' => 'ESPERA'])->assertCreated()->json('order.order_id');
    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('draft')
        ->and(usosDelCupon($id))->toBe([1, 1]);
    $otro->pedir($linea, ['coupon_code' => 'ESPERA'])->assertStatus(422);

    Bold::$estado = 'REJECTED';
    Bold::avisar(Bold::referencia($venta), 'SALE_REJECTED')->assertOk()->assertJsonPath('resultado', 'rechazado');
    expect(usosDelCupon($id))->toBe([0, 0]);

    $suyo = (int) $otro->pedir($linea, ['coupon_code' => 'ESPERA'])->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $suyo)->value('discount'))->toBe(700.0)
        ->and(usosDelCupon($id))->toBe([1, 1]);
});

it('el cobro aprobado gasta el cupón', function () {
    $e = Pedidos::armar();
    $otro = otroVecinoDe($e);
    $id = cuponDeUnUso(['code' => 'PAGADO', 'max_uses' => 1]);
    $linea = [Pedidos::unidades($e->arroz->product_id, 2)];

    $venta = (int) $e->pedir($linea, ['methods_id' => 5, 'coupon_code' => 'PAGADO'])->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($venta))->assertOk()->assertJsonPath('resultado', 'cobrado');

    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('pending')
        ->and(usosDelCupon($id))->toBe([1, 1]);
    $otro->pedir($linea, ['coupon_code' => 'PAGADO'])->assertStatus(422);
});

it('el intento fallido no gasta el tope por persona, y el pedido que sí entra lo gasta', function () {
    $e = Pedidos::armar();
    $id = cuponDeUnUso(['code' => 'MIO', 'max_uses_per_user' => 1]);
    $linea = [Pedidos::unidades($e->arroz->product_id, 2)];

    Bold::$cerrada = true;
    $e->pedir($linea, ['methods_id' => 5, 'coupon_code' => 'MIO'])->assertStatus(422);
    $fallida = (int) DB::table('sales')->where('business_id', $e->negocio->id)->value('id');
    expect(DB::table('payments')->where('sale_id', $fallida)->value('status'))->toBe('failed')
        ->and(DB::table('sale_discounts')->where('sale_id', $fallida)->value('coupon_id'))->toBe($id);

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ads/coupons/validate', ['code' => 'MIO', 'subtotal' => 7000])->assertOk()
        ->assertJsonPath('valid', true);

    Bold::$cerrada = false;
    $e->pedir($linea, ['coupon_code' => 'MIO'])->assertCreated();
    $e->pedir($linea, ['coupon_code' => 'MIO'])->assertStatus(422)
        ->assertJsonPath('message', 'Ya usaste este cupón el número máximo de veces.');
});

it('la promoción tampoco se gasta con el cobro fallido', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', [
        'texto' => 'Todo el arroz al 10%', 'tipo' => 'porcentaje', 'porcentaje' => 10, 'max_usos' => 1,
    ])->assertCreated();
    $linea = [Pedidos::unidades($e->arroz->product_id, 2)];

    Bold::$cerrada = true;
    $e->pedir($linea, ['methods_id' => 5])->assertStatus(422);
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 0);

    $venta = (int) $e->pedir($linea)->assertCreated()->json('order.order_id');
    // Al 100: el arroz de 3.500 al 10 % = 3.150 → 3.200, −300 por unidad.
    expect((float) DB::table('sales')->where('id', $venta)->value('discount'))->toBe(600.0);
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 1);
});

it('el cobro que nadie paga deja de apartar el uso pasada una hora', function () {
    $e = Pedidos::armar();
    $id = cuponDeUnUso(['code' => 'OLVIDADO', 'max_uses' => 1, 'max_uses_per_user' => 1]);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5, 'coupon_code' => 'OLVIDADO'])->assertCreated();

    Carbon::setTestNow(now()->addMinutes(59));
    expect(usosDelCupon($id)[0])->toBe(1);

    // La base usa su propio reloj (lo prueba integridad.sql); aquí, la cuenta de la app.
    Carbon::setTestNow(now()->addMinutes(2));
    expect(usosDelCupon($id)[0])->toBe(0);
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ads/coupons/validate', ['code' => 'OLVIDADO', 'subtotal' => 7000])->assertOk()
        ->assertJsonPath('valid', true);
});
