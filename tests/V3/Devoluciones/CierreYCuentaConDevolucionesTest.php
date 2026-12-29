<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// Un día con devolución en caja, devolución a saldo y un cambio por dañado: todo debe cuadrar.
function diaConDevoluciones(): array
{
    $e = Pedidos::armar();
    DB::table('business_products')->where('id', $e->arroz->id)->update(['unit_cost' => 2000]);
    $venta = Devoluciones::delMostrador($e, 3);
    $pedido = Devoluciones::pedidoEntregado($e, 3);

    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1, 'al_estante' => 0]], 'motivo' => 'danado',
    ])->assertCreated();
    Devoluciones::cambiar($e, 'ventas-mostrador', $venta, ['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1, 'modo' => 'mismo'])
        ->assertCreated();

    return [$e, $venta, $pedido];
}

it('el Cierre del día separa lo devuelto en caja y en saldo, y «te liquida» es el neto del corte', function () {
    [$e, , $pedido] = diaConDevoluciones();
    $alSaldo = DB::table('returns')->where('sale_id', $pedido)->first();

    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();

    expect($c['devoluciones']['cuantas'])->toBe(2)
        ->and((float) $c['devoluciones']['total'])->toBe(7000.0)
        ->and((float) $c['devoluciones']['por_destino']['caja'])->toBe(3500.0)
        ->and((float) $c['devoluciones']['por_destino']['saldo'])->toBe(3500.0)
        ->and((float) $c['devoluciones']['por_destino']['bold'])->toBe(0.0)
        ->and($c['devoluciones']['cambios_danados'])->toMatchArray(['cuantos' => 1])
        ->and((float) $c['devoluciones']['cambios_danados']['costo'])->toBe(2000.0)
        // Lo dañado del pedido no volvió al estante: su costo es pérdida, junto al del cambio.
        ->and((float) $c['devoluciones']['perdida_por_danados'])->toBe(4000.0)
        ->and((float) $c['ventas'])->toBe(round((float) $c['ventas_antes_de_devoluciones'] - 7000, 2))
        ->and((float) $c['caja']['devoluciones_en_efectivo'])->toBe(3500.0)
        ->and((float) $c['ya_en_efectivo'])->toBe(round((float) $c['mostrador']['efectivo'] + (float) $c['por_forma']['efectivo']['total'] - 3500, 2))
        ->and((float) $c['devoluciones']['resta_al_corte'])->toBe((float) $alSaldo->settlement_adjustment)
        // No salió plata: la tienda guarda el saldo para la próxima compra del cliente.
        ->and((float) $c['devoluciones']['saldo_generado'])->toBe(3500.0)
        ->and(round((float) $c['te_corresponde'] - (float) $c['ya_en_efectivo'] - (float) $c['fiado']
            - (float) $c['transferencia'] - (float) $c['con_saldo'] + (float) $c['devoluciones']['saldo_generado'], 2))
        ->toBe((float) $c['te_liquida']);

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $id = $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');
    expect((float) $c['te_liquida'])->toBe((float) DB::table('settlements')->where('id', $id)->value('net_payable'));
});

it('Cuánto te queda resta lo devuelto y muestra la pérdida por dañados aparte', function () {
    [$e] = diaConDevoluciones();
    $hoy = now()->toDateString();

    Sanctum::actingAs($e->dueno);
    $q = $this->getJson("/v1/negocio/cuanto-te-queda?desde={$hoy}&hasta={$hoy}")->assertOk()->json();

    // Vendió 6 arroces a $3.500 y le devolvieron 2; el costo es de los 4 que se quedó el cliente.
    expect((float) $q['ventas_antes_de_devoluciones'])->toBe(21000.0)
        ->and((float) $q['devoluciones'])->toBe(7000.0)
        ->and((float) $q['ventas'])->toBe(14000.0)
        ->and((float) $q['costo_de_lo_vendido'])->toBe(8000.0)
        ->and((float) $q['perdida_por_danados'])->toBe(4000.0)
        ->and((float) $q['queda'])->toBe(round(14000 - 8000 - (float) $q['comision'] - (float) $q['gastos'] - 4000
            - (float) $q['comision_bold_devoluciones'], 2));
});

it('el Resumen general resta lo devuelto como Cuánto te queda: ventas, ventas por día y promedio', function () {
    [$e] = diaConDevoluciones();
    $hoy = now()->toDateString();

    Sanctum::actingAs($e->dueno);
    $q = $this->getJson("/v1/negocio/cuanto-te-queda?desde={$hoy}&hasta={$hoy}")->assertOk()->json();
    $t = $this->getJson("/v1/negocio/pedidos/historial?desde={$hoy}&hasta={$hoy}")->assertOk()->json('totales');
    $r = $this->getJson("/v1/negocio/resumen-por-dia?desde={$hoy}&hasta={$hoy}")->assertOk()->json();

    // Las tarjetas de ventas y del promedio salen de `vendido`; la gráfica, del `vendido` de cada día.
    expect((float) $t['vendido'])->toBe((float) $q['ventas'])->toBe(14000.0)
        ->and((float) $t['vendido_antes_de_devoluciones'])->toBe(21000.0)
        ->and((float) $t['devoluciones'])->toBe(7000.0)
        ->and(round((float) $t['vendido_app'] + (float) $t['vendido_mostrador'], 2))->toBe(21000.0)
        ->and((float) $r['totales']['vendido'])->toBe(14000.0)
        ->and((float) $r['dias'][0]['vendido'])->toBe(14000.0)
        ->and((float) $r['dias'][0]['devoluciones'])->toBe(7000.0)
        // Lo devuelto no es una venta más: el promedio divide entre las mismas ventas de antes.
        ->and($t['ventas'])->toBe($r['totales']['pedidos'] + $r['totales']['ventas_mostrador']);
});
