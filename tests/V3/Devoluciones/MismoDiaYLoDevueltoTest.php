<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2026-12-28): solo el mismo día, y el valor cambia solo si salió plata.
function cerrarHoy(int $negocioId, ?Carbon $cuando = null): void
{
    $hoy = now()->toDateString();
    $conteo = DB::table('cash_day_counts')->insertGetId([
        'business_id' => $negocioId, 'day' => $hoy, 'expected_amount' => 0, 'counted_amount' => 0, 'counted_by' => null,
    ]);
    DB::table('cash_day_closings')->insert([
        'business_id' => $negocioId, 'day' => $hoy, 'cash_day_count_id' => $conteo, 'expected_amount' => 0,
        'counted_amount' => 0, 'difference' => 0, 'snapshot' => '{}', 'closed_at' => $cuando ?? now(),
    ]);
}

it('después del Cierre del día ya no se devuelve ni se cambia lo vendido antes de cerrar', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 2);
    $venta = Devoluciones::delMostrador($e, 2);
    // La base fecha la venta con su reloj: el cierre queda un minuto después.
    cerrarHoy($e->negocio->id, now()->addMinute());

    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertStatus(422)->assertJsonPath('message', 'Solo se puede devolver o cambiar el mismo día, antes de cerrar el día.');
    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1, 'modo' => 'mismo'])
        ->assertStatus(422);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$pedido}/devolvible")->assertOk()
        ->assertJsonPath('data.se_puede', false)->assertJsonPath('data.por_que', 'Solo se puede devolver o cambiar el mismo día, antes de cerrar el día.');
    expect(DB::table('returns')->whereIn('sale_id', [$pedido, $venta])->count())->toBe(0);
});

it('lo vendido después del cierre sí se puede devolver, y lo de ayer no', function () {
    $e = Pedidos::armar();
    cerrarHoy($e->negocio->id, now()->subMinutes(5));
    $despues = Devoluciones::pedidoEntregado($e, 2);
    $ayer = Devoluciones::pedidoEntregado($e, 2);

    Devoluciones::devolver($e, 'pedidos', $despues, [
        'lineas' => [['linea_id' => Devoluciones::linea($despues), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    // Al día siguiente, la venta de ayer ya no se devuelve.
    Carbon::setTestNow(now()->addDay());
    Devoluciones::devolver($e, 'pedidos', $ayer, [
        'lineas' => [['linea_id' => Devoluciones::linea($ayer), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertStatus(422);
    Carbon::setTestNow();
});

it('Terminados dice lo devuelto con plata y a saldo; el total solo baja con plata', function () {
    $e = Pedidos::armar();
    $conPlata = Devoluciones::pedidoEntregado($e, 3);
    $aSaldo = Devoluciones::pedidoEntregado($e, 3);
    $sinNada = Devoluciones::pedidoEntregado($e, 1);
    Devoluciones::devolver($e, 'pedidos', $conPlata, [
        'lineas' => [['linea_id' => Devoluciones::linea($conPlata), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'efectivo',
    ])->assertCreated();
    Devoluciones::devolver($e, 'pedidos', $aSaldo, [
        'lineas' => [['linea_id' => Devoluciones::linea($aSaldo), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'saldo',
    ])->assertCreated();

    Sanctum::actingAs($e->dueno);
    $hoy = now()->toDateString();
    $lista = collect($this->getJson("/v1/negocio/pedidos/historial?desde={$hoy}&hasta={$hoy}")->assertOk()->json('pedidos.data'))
        ->keyBy('orderSales_id');
    $total = fn (int $id) => (float) DB::table('sales')->where('id', $id)->value('total');

    expect((float) $lista[$conPlata]['devuelto_plata'])->toBe(3500.0)
        ->and((float) $lista[$conPlata]['total_despues'])->toBe(round($total($conPlata) - 3500, 2))
        ->and((float) $lista[$aSaldo]['devuelto_saldo'])->toBe(3500.0)
        ->and((float) $lista[$aSaldo]['devuelto_plata'])->toBe(0.0)
        ->and((float) $lista[$aSaldo]['total_despues'])->toBe($total($aSaldo))
        ->and($lista[$sinNada]['se_puede_devolver'])->toBeTrue();

    $filtrados = collect($this->getJson("/v1/negocio/pedidos/historial?desde={$hoy}&hasta={$hoy}&con_devolucion=1")
        ->assertOk()->json('pedidos.data'))->pluck('orderSales_id')->sort()->values()->all();
    expect($filtrados)->toBe(collect([$conPlata, $aSaldo])->sort()->values()->all());
});

it('lo devolvible dice por línea lo devuelto con plata, a saldo y lo cambiado por uno nuevo', function () {
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 4);
    $linea = Devoluciones::linea($venta);
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => $linea, 'cantidad' => 1, 'modo' => 'mismo'])->assertCreated();

    Sanctum::actingAs($e->dueno);
    $d = $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()->json('data');
    $l = collect($d['lineas'])->firstWhere('linea_id', $linea);

    expect((float) $l['devuelta_plata'])->toBe(1.0)->and((float) $l['devuelta_saldo'])->toBe(0.0)
        ->and((float) $l['cambiada'])->toBe(1.0)
        ->and((float) $d['devuelto_plata'])->toBe(3500.0)
        ->and((float) $d['total_despues'])->toBe(round((float) $d['total'] - 3500, 2))
        ->and($d['se_puede'])->toBeTrue();
});

it('las ventas de hoy del Mostrador llegan por páginas, con lo devuelto y si aún se puede devolver', function () {
    $e = Pedidos::armar();
    $ventas = [];
    for ($i = 0; $i < 6; $i++) {
        $ventas[] = Devoluciones::delMostrador($e, 2);
    }
    Devoluciones::devolver($e, 'ventas-mostrador', $ventas[5], [
        'lineas' => [['linea_id' => Devoluciones::linea($ventas[5]), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    Sanctum::actingAs($e->dueno);
    // Sin página llegan todas, como las pide el panel.
    $todas = $this->getJson('/v1/negocio/ventas-mostrador')->assertOk()->json('data');
    expect($todas['ventas'])->toHaveCount(6)->and($todas)->not->toHaveKey('pagina');

    $p1 = $this->getJson('/v1/negocio/ventas-mostrador?pagina=1&por_pagina=5')->assertOk()->json('data');
    $p2 = $this->getJson('/v1/negocio/ventas-mostrador?pagina=2&por_pagina=5')->assertOk()->json('data');
    $primera = $p1['ventas'][0];

    expect($p1['ventas'])->toHaveCount(5)->and($p2['ventas'])->toHaveCount(1)
        ->and($p1['ultima_pagina'])->toBe(2)->and($p1['cuantas'])->toBe(6)
        // El total es del día entero, no de la página.
        ->and((float) $p1['total'])->toBe((float) $todas['total'])
        ->and($primera['venta_id'])->toBe($ventas[5])
        ->and((float) $primera['devuelto_plata'])->toBe(3500.0)
        ->and((float) $primera['total_despues'])->toBe(round((float) $primera['total'] - 3500, 2))
        ->and($primera['se_puede_devolver'])->toBeTrue();

    cerrarHoy($e->negocio->id, now()->addMinute());
    $despues = $this->getJson('/v1/negocio/ventas-mostrador?pagina=1&por_pagina=5')->assertOk()->json('data.ventas.0');
    expect($despues['se_puede_devolver'])->toBeFalse();
});
