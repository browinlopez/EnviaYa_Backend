<?php

declare(strict_types=1);

use App\Queries\VentasDelNegocio;
use App\Services\Ajustes;
use App\Services\CuentaDelNegocio;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Un 10 % del panel; `$datos` dice quién lo paga (tienda, anunciante o nadie = plataforma).
function cuponQuePaga(string $codigo, array $datos = []): void
{
    Sanctum::actingAs(Personas::con(4));
    test()->postJson('/v1/admin/marketing/coupons', $datos + [
        'code' => $codigo, 'type' => 'percent', 'value' => 10,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
}

function entregadoConCupon(Pedidos $e, string $codigo): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['coupon_code' => $codigo])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    return $id;
}

/** @return array{0: Pedidos, 1: array<string, int>} */
function tresCupones(): array
{
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $anunciante = (int) test()->postJson('/v1/admin/marketing/advertisers', ['name' => 'Gaseosas del Valle'])
        ->assertCreated()->json('id');
    cuponQuePaga('TIENDA10', ['business_id' => $e->negocio->id]);
    cuponQuePaga('VECI10');
    cuponQuePaga('GASEOSA10', ['advertiser_id' => $anunciante]);

    return [$e, [
        'business' => entregadoConCupon($e, 'TIENDA10'),
        'platform' => entregadoConCupon($e, 'VECI10'),
        'advertiser' => entregadoConCupon($e, 'GASEOSA10'),
    ]];
}

it('cada cupón apunta quién lo paga: la tienda, la plataforma o el anunciante', function () {
    [, $ids] = tresCupones();

    foreach ($ids as $fuente => $id) {
        expect(DB::table('sale_discounts')->where('sale_id', $id)->value('funding_source'))->toBe($fuente)
            ->and((float) DB::table('sales')->where('id', $id)->value('discount'))->toBe(700.0);
    }
});

it('el corte de la tienda solo le resta el descuento que paga ella', function () {
    [$e, $ids] = tresCupones();
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');

    $ventas = DB::table('sales')->whereIn('id', $ids)->get()->keyBy('id');
    $renglones = DB::table('settlement_items')->where('settlement_id', $liq)->get()->keyBy('sale_id');
    foreach ($ids as $fuente => $id) {
        $suyo = $fuente === 'business' ? 700.0 : 0.0;
        $v = $ventas[$id];
        expect((float) $renglones[$id]->discount)->toBe($suyo)
            ->and((float) $renglones[$id]->net)->toBe(round((float) $v->subtotal - $suyo - (float) $v->platform_fee, 2));
    }

    $neto = round($ventas->sum(fn ($v) => (float) $v->subtotal - (float) $v->platform_fee) - 700, 2);
    expect((float) DB::table('settlements')->where('id', $liq)->value('discounts'))->toBe(700.0)
        ->and((float) DB::table('settlements')->where('id', $liq)->value('net_payable'))->toBe($neto);
});

it('«cuánto te queda» y las ventas de la tienda solo restan su descuento', function () {
    [$e] = tresCupones();

    $cuenta = app(CuentaDelNegocio::class)->entre((int) $e->negocio->id, now(), now());
    $ventas = VentasDelNegocio::entre((int) $e->negocio->id, now()->startOfDay(), now()->endOfDay());

    expect($cuenta['ventas_app'])->toBe(3 * 7000.0 - 700)
        ->and($ventas['ventas_app'])->toBe(3 * 7000.0 - 700);
});

it('el inversionista ve el descuento de la plataforma como costo y el del anunciante por cobrar', function () {
    config(['inversionista.ver_ingresos' => true]);
    [$e, $ids] = tresCupones();
    $m = (int) DB::table('municipalities')->whereNotIn('id', DB::table('businesses')->whereNotNull('municipality_id')
        ->select('municipality_id'))->orderBy('id')->value('id');
    DB::table('businesses')->where('id', $e->negocio->id)->update(['municipality_id' => $m]);

    Sanctum::actingAs(Personas::con(7));
    $c = $this->getJson('/v1/inversionista/ingresos?'.http_build_query([
        'municipality_id' => $m, 'desde' => now()->subDay()->toDateString(), 'hasta' => now()->addDay()->toDateString(),
    ]))->assertOk()->json('cifras');

    $ventas = DB::table('sales')->whereIn('id', $ids)->get();
    $margen = $ventas->sum(fn ($v) => (float) $v->delivery_fee - (float) $v->courier_fee);
    expect((float) $c['descuentos_plataforma']['valor'])->toBe(700.0)
        ->and((float) $c['por_cobrar_anunciantes']['valor'])->toBe(700.0)
        ->and((float) $c['ingreso']['valor'])->toEqual(round((float) $ventas->sum('platform_fee') + $margen - 700, 2));
});

it('la comisión sale de lo que recibe la tienda: solo el descuento que paga ella la baja', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    [, $ids] = tresCupones();

    foreach ($ids as $fuente => $id) {
        $base = $fuente === 'business' ? 7000 - 700 : 7000;
        expect((float) DB::table('sales')->where('id', $id)->value('platform_fee'))->toBe(round($base * 0.03, 2));
    }
});

it('la promoción de la tienda baja la comisión y el cupón de la plataforma encima no', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    cuponQuePaga('VECI10');
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', ['tipo' => 'porcentaje', 'porcentaje' => 20, 'texto' => 'Promo', 'hasta' => 'semana'])
        ->assertCreated();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['coupon_code' => 'VECI10'])
        ->assertCreated()->json('order.order_id');
    $venta = DB::table('sales')->where('id', $id)->first();

    expect((float) $venta->discount)->toBe(2100.0)
        ->and((float) $venta->platform_fee)->toBe(round((7000 - 1400) * 0.03, 2));
});

it('la bienvenida la paga la plataforma: con una promoción de la tienda solo baja esa', function () {
    Ajustes::guardar([
        'operacion.comision_plataforma' => 0.03,
        'operacion.bono_bienvenida_activo' => true,
        'operacion.bono_bienvenida_porcentaje' => 0.20,
        'operacion.bono_bienvenida_tope' => 4000,
    ], null);
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', ['tipo' => 'porcentaje', 'porcentaje' => 20, 'texto' => 'Promo', 'hasta' => 'semana'])
        ->assertCreated();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $venta = DB::table('sales')->where('id', $id)->first();
    $suyo = (float) DB::table('sale_discounts')->where('sale_id', $id)->where('funding_source', 'business')->sum('amount');

    expect((float) DB::table('sale_discounts')->where('sale_id', $id)->where('type', 'welcome')->sum('amount'))->toBeGreaterThan(0.0)
        ->and($suyo)->toBe(1400.0)
        ->and((float) $venta->platform_fee)->toBe(round((7000 - 1400) * 0.03, 2));
    Ajustes::olvidar();
});
