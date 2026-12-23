<?php

declare(strict_types=1);

use App\Http\Resources\Pedido\PedidoDeLaAppResource;
use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

function ventaDeTresArroces(Pedidos $e, array $extra = []): object
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], $extra)->assertCreated()->json('order.order_id');

    return DB::table('sales')->where('id', $id)->first();
}

function cuponDeLaPlataforma(string $codigo, string $tipo, float $valor): void
{
    Sanctum::actingAs(Personas::con(4));
    test()->postJson('/v1/admin/marketing/coupons', [
        'code' => $codigo, 'type' => $tipo, 'value' => $valor,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
}

it('la comisión sale de la venta de la tienda, no del domicilio', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $v = ventaDeTresArroces(Pedidos::armar());

    expect((float) $v->subtotal)->toBe(10500.0)
        ->and((float) $v->delivery_fee)->toBeGreaterThan(0.0)
        ->and((float) $v->platform_fee)->toBe(round(10500 * 0.03, 2));
});

it('el cupón de la plataforma no baja la comisión: la tienda recibe el subtotal entero', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    cuponDeLaPlataforma('MITAD', 'percent', 50);
    $v = ventaDeTresArroces(Pedidos::armar(), ['coupon_code' => 'MITAD']);

    // Al 100: el 50 % de 10.500 deja 5.250 por pagar, que sube a 5.300 (`Pesos::rebaja`).
    expect((float) $v->discount)->toBe(5200.0)
        ->and((float) $v->platform_fee)->toBe(round(10500 * 0.03, 2));
});

it('sin reparto (la regla actual) el domiciliario no cobra parte del domicilio: queda todo para VeciPa\'Ya', function () {
    $v = ventaDeTresArroces(Pedidos::armar());

    expect((float) $v->delivery_fee)->toBeGreaterThan(0.0)
        ->and((float) $v->courier_fee)->toBe(0.0);
});

it('con envío gratis el cliente no paga domicilio, la plataforma lo subsidia y el domiciliario cobra igual', function () {
    // Si vuelve un reparto, el envío gratis no se lo baja al domiciliario.
    Ajustes::guardar(['operacion.reparto_domiciliario' => 0.25], null);
    cuponDeLaPlataforma('ENVIOGRATIS', 'free_shipping', 0);
    $e = Pedidos::armar();
    $normal = ventaDeTresArroces($e);
    $gratis = ventaDeTresArroces($e, ['coupon_code' => 'ENVIOGRATIS']);

    expect((float) $gratis->delivery_fee)->toBe(0.0)
        ->and((float) $gratis->delivery_subsidy)->toBe((float) $normal->delivery_fee)
        ->and((float) $gratis->courier_fee)->toBe((float) $normal->courier_fee)->toBeGreaterThan(0.0)
        ->and((float) $gratis->discount)->toBe(0.0)
        ->and((float) $gratis->total)->toBe(10500.0);
});

it('el pedido le dice a la tienda cuánto domicilio regaló VeciPa\'Ya', function () {
    cuponDeLaPlataforma('ENVIOGRATIS', 'free_shipping', 0);
    $e = Pedidos::armar();
    $normal = ventaDeTresArroces($e);
    $gratis = ventaDeTresArroces($e, ['coupon_code' => 'ENVIOGRATIS']);
    $ver = fn ($v) => (new PedidoDeLaAppResource(OrdersSales::findOrFail($v->id)))->resolve();

    expect($ver($gratis)['domicilio_gratis'])->toBe((float) $normal->delivery_fee)
        ->and($ver($normal)['domicilio_gratis'])->toBe(0.0);
});

it('para recoger no hay domicilio, subsidio ni pago al domiciliario', function () {
    $v = ventaDeTresArroces(Pedidos::armar(), ['pickup' => true, 'address_id' => null]);

    expect((float) $v->delivery_fee)->toBe(0.0)
        ->and((float) $v->delivery_subsidy)->toBe(0.0)
        ->and((float) $v->courier_fee)->toBe(0.0);
});

it('cambiar la comisión no reescribe pedidos ya hechos; los nuevos usan la nueva', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    $antes = ventaDeTresArroces($e);

    Ajustes::guardar(['operacion.comision_plataforma' => 0.10], null);
    $despues = ventaDeTresArroces($e);

    expect((float) DB::table('sales')->where('id', $antes->id)->value('platform_fee'))->toBe(315.0)
        ->and((float) $despues->platform_fee)->toBe(1050.0);
});

it('un producto a $0 en el carrito no entra: 422 y no se crea el pedido', function () {
    $e = Pedidos::armar();
    $gratis = Surtido::oferta($e->negocio, 0, 5);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1), Pedidos::unidades($gratis->product_id, 2)])->assertStatus(422);

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'address_id' => $e->direccion->id,
        'products' => [Pedidos::unidades($gratis->product_id, 1)]])->assertStatus(422);
});

it('la comisión va en pesos enteros: al 1,5 % un arroz de $3.500 deja $53 y el neto cuadra al peso', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.015], null);
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $v = DB::table('sales')->where('id', $id)->first();

    expect((float) $v->subtotal)->toBe(3500.0)
        ->and((float) $v->platform_fee)->toBe(53.0)
        ->and(fmod((float) $v->subtotal - (float) $v->platform_fee, 1.0))->toBe(0.0);
});
