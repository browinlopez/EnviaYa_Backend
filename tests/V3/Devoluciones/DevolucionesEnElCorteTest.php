<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

function corteDeHoyConDevoluciones(Pedidos $e): array
{
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $id = (int) test()->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');

    return test()->getJson("/v1/admin/settlements/{$id}")->assertOk()->json();
}

function cuadraElCorte(array $c): float
{
    return round(collect($c['items'])->sum(fn ($i) => (float) $i['net']) + (float) $c['carried_in']
        - (float) $c['counter_cash'] - (float) $c['cobrado_en_tienda'] + (float) $c['adjustments_total'], 2);
}

function devolverUnoASaldo(Pedidos $e, int $pedido): object
{
    $id = Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->json('data.devolucion_id');

    return DB::table('returns')->where('id', $id)->first();
}

it('el corte resta lo devuelto del pedido y recalcula la comisión sobre lo que quedó vendido', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 3);
    $venta = DB::table('sales')->where('id', $pedido)->first();
    $d = devolverUnoASaldo($e, $pedido);

    // 1 de 3 arroces a saldo: el corte no descuenta los $3.500, solo devuelve esa parte de la comisión.
    expect((float) $d->platform_fee_back)->toBe(round((float) $venta->platform_fee / 3, 2))
        ->and((float) $d->settlement_adjustment)->toBe(round(-(float) $d->platform_fee_back, 2));

    $c = corteDeHoyConDevoluciones($e);
    $item = collect($c['items'])->firstWhere('order_id', $pedido);
    // Sin cupón: lo de la tienda es el subtotal menos la comisión.
    $sinDevolver = (float) $venta->subtotal - (float) $venta->platform_fee;

    expect((float) $item['net'])->toBe(round($sinDevolver - (float) $d->settlement_adjustment, 2))
        ->and((float) $item['returned'])->toBe((float) $d->settlement_adjustment)
        ->and((float) $item['comision'])->toBe(round((float) $venta->platform_fee - (float) $d->platform_fee_back, 2))
        ->and((float) $c['platform_fee'])->toBe(round((float) $venta->platform_fee - (float) $d->platform_fee_back, 2))
        ->and((float) $c['returns_total'])->toBe((float) $d->settlement_adjustment)
        ->and(cuadraElCorte($c))->toBe((float) $c['net_payable'])
        ->and(DB::table('returns')->where('id', $d->id)->value('settlement_id'))->toBe($c['id']);

    // La base acepta aprobarlo: el neto sigue siendo la suma de sus renglones más el arrastre.
    $this->putJson("/v1/admin/settlements/{$c['id']}", ['state' => 1])->assertOk();

    Sanctum::actingAs($e->dueno);
    $tienda = $this->getJson("/v1/negocio/cortes/{$c['id']}")->assertOk();
    expect((float) $tienda->json('devoluciones'))->toBe((float) $d->settlement_adjustment)
        ->and((float) $tienda->json('pedidos.0.devuelto'))->toBe((float) $d->settlement_adjustment);

    // La comisión neta más la devuelta es la de los pedidos; el porcentaje es el que congelaron.
    $pct = round((float) $venta->platform_fee / (float) $venta->subtotal * 100, 1);
    foreach ([$tienda->json(), collect($this->getJson('/v1/negocio/cortes')->assertOk()->json('data'))->firstWhere('id', $c['id'])] as $f) {
        expect((float) $f['comision_devuelta'])->toBe((float) $d->platform_fee_back)
            ->and(round((float) $f['comision_veci'] + (float) $f['comision_devuelta'], 2))->toBe((float) $venta->platform_fee)
            ->and((float) $f['comision_porcentaje'])->toBe($pct)
            ->and((float) $f['devoluciones_tardias'])->toBe(0.0);
    }
});

it('si los pedidos de un corte congelaron porcentajes distintos, el corte no inventa uno', function () {
    $e = Pedidos::armar();
    // La comisión cambió entre los dos pedidos: cada uno congeló la suya.
    Ajustes::guardar(['operacion.comision_plataforma' => 0.015], null);
    $uno = Devoluciones::pedidoEntregado($e, 1);
    Ajustes::guardar(['operacion.comision_plataforma' => 0.05], null);
    $otro = Devoluciones::pedidoEntregado($e, 1);
    expect(DB::table('sales')->whereIn('id', [$uno, $otro])->pluck('platform_fee')->unique())->toHaveCount(2);

    $c = corteDeHoyConDevoluciones($e);
    $this->putJson("/v1/admin/settlements/{$c['id']}", ['state' => 1])->assertOk();

    Sanctum::actingAs($e->dueno);
    $f = $this->getJson("/v1/negocio/cortes/{$c['id']}")->assertOk()->json();
    expect($f['comision_porcentaje'])->toBeNull()->and((float) $f['comision_devuelta'])->toBe(0.0)
        ->and(collect($f['pedidos'])->pluck('pedido_id')->sort()->values()->all())->toBe([$uno, $otro]);
});

it('lo devuelto después de un corte aprobado se descuenta en el siguiente como ajuste', function () {
    $e = Pedidos::armar();
    $viejo = Devoluciones::pedidoEntregado($e, 2);
    $primero = corteDeHoyConDevoluciones($e);
    $this->putJson("/v1/admin/settlements/{$primero['id']}", ['state' => 1])->assertOk();

    $d = devolverUnoASaldo($e, $viejo);
    $nuevo = Devoluciones::pedidoEntregado($e, 1);
    $c = corteDeHoyConDevoluciones($e);

    $ajuste = DB::table('settlement_adjustments')->where('return_id', $d->id)->first();
    expect(collect($c['items'])->pluck('order_id')->all())->toBe([$nuevo])
        ->and((float) $ajuste->amount)->toBe(-(float) $d->settlement_adjustment)
        ->and($ajuste->settlement_id)->toBe($c['id'])
        ->and($ajuste->reason)->toContain("#{$viejo}")
        ->and((float) $c['adjustments_total'])->toBe(-(float) $d->settlement_adjustment)
        ->and((float) $c['returns_total'])->toBe((float) $d->settlement_adjustment)
        ->and(cuadraElCorte($c))->toBe((float) $c['net_payable']);
    // El cobrado en la tienda sale por resta: si lo tardío no bajara el neto, se lo tragaría ahí.
    expect((float) $c['cobrado_en_tienda'])->toBe((float) DB::table('sales')->where('id', $nuevo)->value('total'));
    // El neto de verdad baja: lo del pedido nuevo, lo que arrastra y menos lo devuelto tarde.
    $arrastre = $c['carried_from_id'] ? (float) DB::table('settlements')->where('id', $c['carried_from_id'])->value('net_payable') : 0.0;
    expect((float) $c['net_payable'])->toBe(round(collect($c['items'])->sum(fn ($i) => (float) $i['net']) + $arrastre
        - (float) $c['counter_cash'] - (float) $c['cobrado_en_tienda'] - (float) $d->settlement_adjustment, 2));
    $this->putJson("/v1/admin/settlements/{$c['id']}", ['state' => 1])->assertOk();

    // La tienda la ve en `ajustes` y en `devoluciones`; `devoluciones_tardias` dice cuánto se repite.
    Sanctum::actingAs($e->dueno);
    $suyos = collect($this->getJson('/v1/negocio/cortes')->assertOk()->json('data'))->keyBy('id');
    expect((float) $suyos[$c['id']]['devoluciones_tardias'])->toBe((float) $d->settlement_adjustment)
        ->and((float) $suyos[$c['id']]['ajustes'])->toBe(-(float) $d->settlement_adjustment)
        ->and((float) $suyos[$c['id']]['devoluciones'])->toBe((float) $d->settlement_adjustment)
        ->and((float) $suyos[$primero['id']]['devoluciones_tardias'])->toBe(0.0);
    expect($this->getJson("/v1/negocio/cortes/{$c['id']}")->assertOk()->json('devoluciones_tardias'))
        ->toEqual((float) $d->settlement_adjustment);
    Sanctum::actingAs(Personas::con(4));

    // Un tercer corte ya no la vuelve a cobrar.
    Devoluciones::pedidoEntregado($e, 1);
    $tercero = corteDeHoyConDevoluciones($e);
    expect((float) $tercero['adjustments_total'])->toBe(0.0)->and((float) $tercero['returns_total'])->toBe(0.0);
});

it('anular el corte suelta la devolución para el próximo', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 2);
    $d = devolverUnoASaldo($e, $pedido);
    $c = corteDeHoyConDevoluciones($e);

    $this->deleteJson("/v1/admin/settlements/{$c['id']}")->assertOk();
    expect(DB::table('returns')->where('id', $d->id)->value('settlement_id'))->toBeNull();

    $otra = corteDeHoyConDevoluciones($e);
    expect((float) $otra['returns_total'])->toBe((float) $d->settlement_adjustment);
});

it('la comisión de Bold que paga la tienda por una devolución sale aparte en su corte', function () {
    Bold::falso();
    Ajustes::olvidar();
    Ajustes::guardar(['pasarela.bold_tarjeta_porcentaje' => 0.0299, 'pasarela.bold_tarjeta_fijo' => 300, 'pasarela.bold_iva' => 0.19], null);
    Carbon::setTestNow(Carbon::parse('today 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    $danado = Devoluciones::pedidoEntregado($e, 1, conTarjeta: true);
    $sinCulpa = Devoluciones::pedidoEntregado($e, 1, conTarjeta: true);
    // Pasadas las 9 p. m. ya no se anula: es reembolso y Bold cobra su comisión.
    Carbon::setTestNow(Carbon::parse('today 21:30', 'America/Bogota'));
    foreach ([[$danado, 'danado'], [$sinCulpa, 'no_lo_quiere']] as [$pedido, $motivo]) {
        Devoluciones::devolver($e, 'pedidos', $pedido, [
            'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => $motivo, 'destino' => 'medio_original',
        ])->assertCreated();
    }
    Bold::$reembolso = 'APPROVED';
    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();
    $deLaTienda = (float) DB::table('returns')->where('sale_id', $danado)->value('gateway_fee');

    $c = corteDeHoyConDevoluciones($e);
    $this->putJson("/v1/admin/settlements/{$c['id']}", ['state' => 1])->assertOk();

    Sanctum::actingAs($e->dueno);
    expect($deLaTienda)->toBeGreaterThan(0.0)
        ->and((float) $this->getJson("/v1/negocio/cortes/{$c['id']}")->assertOk()->json('bold_devoluciones_tienda'))->toBe($deLaTienda)
        ->and((float) collect($this->getJson('/v1/negocio/cortes')->assertOk()->json('data'))->firstWhere('id', $c['id'])['bold_devoluciones_tienda'])
        ->toBe($deLaTienda);
});
