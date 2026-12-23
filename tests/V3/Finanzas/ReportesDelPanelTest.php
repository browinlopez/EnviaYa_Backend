<?php

declare(strict_types=1);

use App\Exports\Comercials\TopBusinessesSheet;
use App\Exports\Comercials\UsersSheet;
use App\Exports\Financial\IncomeBusinessSheet;
use App\Exports\Financial\OrdersDetailSheet;
use App\Exports\Financial\PaymentsToStoreSheet;
use App\Exports\operational\CancelacionesSheet;
use App\Exports\operational\ResumenOperativoSheet;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un entregado de dos arroces, un cancelado y una venta de mostrador, que no es pedido.
function datosDeLosReportes(): object
{
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);

    $cancelado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->vecino);
    test()->putJson("/v1/orders/{$cancelado}/cancel", ['motivo' => 'Me equivoqué'])->assertOk();

    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 3]],
        'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $venta = DB::table('sales')->where('id', $entregado)->first(['total', 'subtotal', 'delivery_fee', 'courier_fee', 'platform_fee']);

    return (object) ['e' => $e, 'entregado' => $entregado, 'cancelado' => $cancelado, 'venta' => $venta,
        'q' => ['business_id' => $e->negocio->id, 'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString()]];
}

function reporteDelPanel(object $d, string $ruta, array $extra = []): array
{
    Sanctum::actingAs(Personas::con(4));

    return test()->getJson('/v1/admin/'.$ruta.'?'.http_build_query($extra + $d->q))->assertOk()->json();
}

it('el financiero suma solo el pedido entregado: ni el cancelado ni el mostrador', function () {
    $d = datosDeLosReportes();
    $r = reporteDelPanel($d, 'reports/financial');

    expect($r['totals']['orders'])->toBe(1)
        ->and((float) $r['totals']['revenue'])->toEqual((float) $d->venta->total)
        ->and((float) $r['totals']['subtotal'])->toEqual(7000.0)
        ->and((float) $r['totals']['delivery_fees'])->toEqual((float) $d->venta->delivery_fee)
        ->and((float) $r['totals']['courier_earnings'])->toEqual((float) $d->venta->courier_fee)
        ->and(array_sum(array_column($r['series'], 'orders')))->toBe(1)
        ->and($r['period']['days'])->toBe(3)
        ->and($r['filters'][0]['value'])->toBe($d->e->negocio->name);
});

it('el reparto del financiero cuadra con lo facturado: negocio como en su corte, el resto para VeciPa\'Ya', function () {
    $d = datosDeLosReportes();
    $t = reporteDelPanel($d, 'reports/financial')['totals'];
    $alNegocio = (float) $d->venta->subtotal - (float) $d->venta->platform_fee;

    expect((float) $t['business_net'])->toEqual($alNegocio)
        ->and((float) $t['platform_fees'])->toEqual((float) $d->venta->platform_fee)
        ->and((float) $t['business_net'] + (float) $t['platform_net'] + (float) $t['courier_earnings'])
        ->toEqual((float) $t['revenue']);
});

it('el financiero saca el mostrador como su propio canal, sin mezclarlo con la app', function () {
    $d = datosDeLosReportes();
    $r = reporteDelPanel($d, 'reports/financial');

    // La venta de mostrador que armó el helper (3 unidades), por su total real.
    $posTotal = (float) DB::table('sales')
        ->where('business_id', $d->e->negocio->id)->where('channel', 'pos')->where('status', 'completed')
        ->sum('total');

    $app = collect($r['channels'])->firstWhere('channel', 'app');
    $pos = collect($r['channels'])->firstWhere('channel', 'pos');

    expect($posTotal)->toBeGreaterThan(0.0)
        // El mostrador aparece como canal, con su plata y su conteo.
        ->and($pos['orders'])->toBe(1)
        ->and((float) $pos['revenue'])->toEqual($posTotal)
        ->and((float) $r['pos']['revenue'])->toEqual($posTotal)
        ->and((float) $r['pos']['revenue_prev'])->toEqual(0.0)
        // La app sigue intacta: su canal y el titular `totals` cuentan solo el pedido entregado.
        ->and((float) $app['revenue'])->toEqual((float) $d->venta->total)
        ->and((float) $r['totals']['revenue'])->toEqual((float) $d->venta->total)
        // La serie diaria lleva el mostrador aparte y suma lo mismo.
        ->and(array_sum(array_column($r['series'], 'pos_revenue')))->toEqual($posTotal);
});

it('el comercial cuenta unidades y productos de sale_items con los nombres de antes', function () {
    $d = datosDeLosReportes();
    $r = reporteDelPanel($d, 'reports/commercial');

    expect($r['totals'])->toMatchArray(['units' => 2, 'distinct_products' => 1, 'orders' => 1, 'units_per_order' => 2])
        ->and($r['top_products'])->toHaveCount(1)
        ->and(array_keys($r['top_products'][0]))->toBe(['products_id', 'name', 'sold', 'revenue'])
        ->and($r['top_products'][0]['products_id'])->toBe($d->e->arroz->product_id)
        ->and((float) $r['top_products'][0]['sold'])->toEqual(2.0)
        ->and((float) $r['top_products'][0]['revenue'])->toEqual(7000.0)
        ->and(array_keys($r['by_category'][0]))->toBe(['name', 'units', 'revenue']);
});

it('el operacional cuenta el cancelado aparte y al domiciliario con su entrega', function () {
    $d = datosDeLosReportes();
    $r = reporteDelPanel($d, 'reports/operational');

    expect($r['totals']['delivered'])->toBe(1)
        ->and($r['totals']['total_orders'])->toBe(2)
        ->and($r['totals']['fulfillment_rate'])->toEqual(50)
        ->and($r['couriers'])->toHaveCount(1)
        ->and($r['couriers'][0]['domiciliary_id'])->toBe(Flota::domiId($d->e->domi))
        ->and($r['couriers'][0]['delivered'])->toBe(1);
});

it('el reporte por negocio y su desglose leen businesses con busines_id, tipo y ciudad', function () {
    $d = datosDeLosReportes();
    $r = reporteDelPanel($d, 'reports/businesses');
    $fila = $r['businesses'][0];

    expect($r['totals'])->toMatchArray(['businesses' => 1, 'active' => 1, 'orders' => 2, 'cancelled' => 1])
        ->and(array_keys($fila))->toBe(['busines_id', 'name', 'qualification', 'municipality', 'type_name', 'orders',
            'delivered', 'cancelled', 'revenue', 'subtotal', 'buyers', 'avg_ticket', 'cancel_rate'])
        ->and($fila['busines_id'])->toBe($d->e->negocio->id)
        ->and($fila['type_name'])->toBe(DB::table('business_categories')->where('id', 1)->value('name'))
        ->and([$fila['orders'], $fila['delivered'], $fila['cancelled'], $fila['buyers']])->toBe([2, 1, 1, 1])
        ->and((float) $fila['revenue'])->toEqual((float) $d->venta->total)
        ->and($fila['cancel_rate'])->toEqual(50);

    $desglose = reporteDelPanel($d, 'reports-desglose', ['metric' => 'cancelled']);
    expect($desglose['metric'])->toBe('cancelled')
        ->and($desglose['businesses'][0]['busines_id'])->toBe($d->e->negocio->id);
});

it('el filtro por conjunto cuenta al comprador que vive o vivió en él (ADR-008, hecho 12)', function () {
    $d = datosDeLosReportes();
    $c = Conjunto::armar();

    expect(reporteDelPanel($d, 'reports/businesses', ['complex_id' => $c->id])['totals']['orders'])->toBe(0);

    $c->direccion($d->e->vecino, '1', '101')->update(['state' => 0]);
    expect(Conjunto::residencias($d->e->vecino, false))->toHaveCount(1)
        ->and(reporteDelPanel($d, 'reports/businesses', ['complex_id' => $c->id])['totals']['orders'])->toBe(2);
});

it('los tres libros de Excel se arman y sus hojas leen la plata de la V3', function () {
    $d = datosDeLosReportes();
    Sanctum::actingAs(Personas::con(4));
    foreach (['financial', 'commercial', 'operational'] as $k) {
        $r = $this->get("/v1/admin/reports/{$k}/excel?".http_build_query($d->q))->assertOk();
        expect((string) $r->headers->get('content-disposition'))->toContain('.xlsx');
    }
    $this->getJson('/v1/admin/reports/businesses/excel')->assertNotFound();

    [$desde, $hasta] = [now()->subDay()->startOfDay(), now()->addDay()->endOfDay()];
    $negocio = $d->e->negocio->id;
    $ingresos = (new IncomeBusinessSheet($negocio, $desde, $hasta))->collection();
    $detalle = (new OrdersDetailSheet($negocio, null, $desde, $hasta))->collection();
    expect($ingresos)->toHaveCount(1)
        ->and((int) $ingresos[0]->pedidos)->toBe(1)
        ->and((float) $ingresos[0]->total_ingresos)->toEqual((float) $d->venta->total)
        ->and($detalle->pluck('pedido_id')->all())->toBe([$d->entregado])
        ->and((float) $detalle[0]->valor_domicilio)->toEqual((float) $d->venta->delivery_fee);

    $tiendas = (new TopBusinessesSheet($desde, $hasta))->collection()->firstWhere('Negocio', $d->e->negocio->name);
    $cancelaciones = (new CancelacionesSheet($desde, $hasta))->collection()->pluck('Pedido')->all();
    $resumen = (new ResumenOperativoSheet($desde, $hasta))->array();
    expect($tiendas['Total Pedidos'])->toBe(2)
        ->and($cancelaciones)->toContain($d->cancelado)
        ->and($cancelaciones)->not->toContain($d->entregado)
        ->and($resumen[2][0])->toBe('Tasa de Cancelaciones (%)')
        ->and((new UsersSheet($desde, $hasta))->collection()->firstWhere('Usuario', $d->e->vecino->name))
        ->toMatchArray(['Tipo de Usuario' => 'Nuevo', 'Pedidos Realizados' => 2]);
});

it('los pagos a negocios son los giros pagados de sus cortes, no lo vendido', function () {
    $d = datosDeLosReportes();
    $negocio = $d->e->negocio->id;
    $corte = DB::table('settlements')->insertGetId([
        'type' => 'business', 'business_id' => $negocio, 'period_start' => now()->toDateString(),
        'period_end' => now()->toDateString(), 'gross' => 7000, 'net_payable' => 7000,
    ]);
    DB::table('settlement_items')->insert(['settlement_id' => $corte, 'sale_id' => $d->entregado, 'gross' => 7000,
        'net' => 7000, 'settlement_type' => 'business']);
    DB::table('settlements')->where('id', $corte)->update(['status' => 'approved', 'approved_at' => now()]);
    foreach ([['paid', 3000], ['paid', 1000], ['pending', 3000]] as $i => [$estado, $monto]) {
        DB::table('payouts')->insert(['settlement_id' => $corte, 'amount' => $monto, 'status' => $estado,
            'provider' => 'nequi', 'idempotency_key' => (string) Str::uuid(), 'paid_at' => $estado === 'paid' ? now() : null]);
    }

    $filas = (new PaymentsToStoreSheet($negocio, now()->subDay(), now()->addDay()))->collection();

    expect($filas)->toHaveCount(1)
        ->and((int) $filas[0]->pedidos)->toBe(1)
        ->and((float) $filas[0]->total_tendero)->toEqual(4000.0)
        ->and(DB::table('v_settlement_payouts')->where('settlement_id', $corte)->value('outstanding'))->toEqual(3000);
});
