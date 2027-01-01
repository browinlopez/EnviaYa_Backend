<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// Un día de todo: recogidos, a domicilio, Mostrador en efectivo y fiado, una devolución y un abono.
function diaDeTodo(): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();

    // App: 2 arroces recogidos en efectivo (7.000) y 1 recogido fiado (3.500).
    Devoluciones::pedidoEntregado($e, 2);
    $fiado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $fiado, 2)->assertOk();
    $e->mover($e->dueno, $fiado, 4, ['pin' => PinDeEntrega::de($fiado)])->assertOk();

    // App: 1 arroz a domicilio en efectivo (3.500 de la tienda; el domicilio no es venta suya).
    $domicilio = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $domicilio, 2)->assertOk();
    $e->mover($e->dueno, $domicilio, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $domicilio, 4, ['pin' => PinDeEntrega::de($domicilio)])->assertOk();

    // Mostrador: 3 arroces en efectivo (10.500) y 1 fiado (3.500); se devuelve 1 de los de efectivo.
    $venta = Devoluciones::delMostrador($e, 3);
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'fiado', 'cliente_id' => $e->vecino->getKey(),
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    // El cliente abona 2.000 a lo que debe.
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/creditos/'.$e->vecino->getKey().'/abonos', ['amount' => 2000],
        ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    return $e;
}

it('las cifras del día salen de una sola cuenta y cada desglose suma', function () {
    $e = diaDeTodo();
    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json('cifras');

    expect((float) $c['vendido_app'])->toBe(14000.0)
        ->and((float) $c['vendido_mostrador'])->toBe(14000.0)
        ->and((float) $c['devoluciones'])->toBe(3500.0)
        ->and((float) $c['devoluciones_mostrador'])->toBe(3500.0)
        ->and((float) $c['vendido'])->toBe(24500.0)
        ->and($c['pedidos'])->toBe(3)->and($c['pedidos_recogidos'])->toBe(2)->and($c['pedidos_a_domicilio'])->toBe(1)
        ->and((float) $c['vendido_recogidos'])->toBe(10500.0)->and((float) $c['vendido_a_domicilio'])->toBe(3500.0)
        ->and($c['ventas_mostrador'])->toBe(2)
        ->and((float) $c['por_forma']['efectivo']['total'])->toBe(21000.0)
        ->and((float) $c['por_forma']['fiado']['total'])->toBe(7000.0)
        ->and((float) $c['devuelto']['caja'])->toBe(3500.0)
        ->and((float) $c['efectivo_neto'])->toBe(17500.0)
        ->and((float) $c['abonos'])->toBe(2000.0)
        // 28.000 vendidos − 7.000 fiados − 3.500 devueltos de la caja + 2.000 abonados.
        ->and((float) $c['entro'])->toBe(19500.0)
        ->and((float) $c['entro_mostrador'])->toBe(9000.0);

    $formas = collect($c['por_forma'])->sum(fn ($f) => (float) $f['total']);
    expect(round($formas, 2))->toBe((float) $c['vendido_antes_de_devoluciones'])
        ->and(round((float) $c['vendido_app'] + (float) $c['vendido_mostrador'] - (float) $c['devoluciones'], 2))->toBe((float) $c['vendido']);
});

it('Cierre, Tu plata, Lo que entró, Historial, el Mostrador y el inicio dicen las mismas cifras', function () {
    $e = diaDeTodo();
    $hoy = now()->toDateString();
    Sanctum::actingAs($e->dueno);

    $cierre = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    $c = $cierre['cifras'];
    $cuenta = $this->getJson("/v1/negocio/cuanto-te-queda?desde={$hoy}&hasta={$hoy}")->assertOk()->json();
    $historial = $this->getJson("/v1/negocio/pedidos/historial?desde={$hoy}&hasta={$hoy}")->assertOk()->json();
    $ingresos = $this->getJson('/v1/negocio/ingresos')->assertOk()->json();
    $rango = $this->getJson("/v1/negocio/ingresos?desde={$hoy}&hasta={$hoy}")->assertOk()->json('rango');
    $porDia = $this->getJson("/v1/negocio/resumen-por-dia?desde={$hoy}&hasta={$hoy}")->assertOk()->json('totales');
    $mostrador = $this->getJson('/v1/negocio/ventas-mostrador')->assertOk()->json('data');
    $stats = $this->getJson('/v1/negocio/me')->assertOk()->json('stats');

    // Lo vendido, ya sin lo devuelto, es uno solo en todas partes.
    expect((float) $cierre['ventas'])->toBe((float) $c['vendido'])
        ->and((float) $cuenta['ventas'])->toBe((float) $c['vendido'])
        ->and((float) $cuenta['cifras']['vendido'])->toBe((float) $c['vendido'])
        ->and((float) $historial['totales']['vendido'])->toBe((float) $c['vendido'])
        ->and((float) $historial['cifras']['vendido'])->toBe((float) $c['vendido'])
        ->and((float) $porDia['vendido'])->toBe((float) $c['vendido'])
        ->and(round((float) $stats['venta_hoy'] - (float) $stats['venta_hoy_devuelto'], 2))->toBe((float) $c['vendido']);

    // La app y el Mostrador antes de devoluciones, y lo devuelto como renglón aparte.
    expect((float) $cuenta['ventas_app'])->toBe((float) $c['vendido_app'])
        ->and((float) $cuenta['ventas_mostrador'])->toBe((float) $c['vendido_mostrador'])
        ->and((float) $cuenta['devoluciones'])->toBe((float) $c['devoluciones'])
        ->and((float) $historial['totales']['vendido_app'])->toBe((float) $c['vendido_app'])
        ->and((float) $historial['totales']['vendido_mostrador'])->toBe((float) $c['vendido_mostrador'])
        ->and((float) $historial['totales']['devoluciones'])->toBe((float) $c['devoluciones'])
        ->and((float) $cierre['mostrador']['total'])->toBe((float) $c['vendido_mostrador'])
        ->and((float) $cierre['valor_pedidos'])->toBe((float) $c['vendido_app'])
        ->and((float) $cierre['devoluciones']['resta_a_tus_ventas'])->toBe((float) $c['devoluciones']);

    // Recogidos y a domicilio: el Cierre marca los mismos pedidos que cuentan las cifras.
    expect(collect($cierre['pedidos'])->where('recogido', true)->count())->toBe($c['pedidos_recogidos'])
        ->and(collect($cierre['pedidos'])->where('recogido', false)->count())->toBe($c['pedidos_a_domicilio']);

    // El efectivo que salió al devolver es el mismo, y el desglose de la caja da lo que debes tener.
    $caja = $cierre['caja'];
    expect((float) $caja['devoluciones_en_efectivo'])->toBe((float) $c['devuelto']['caja'])
        ->and(round((float) $caja['base'] + (float) $caja['pedidos_recogidos'] + (float) $caja['recibido_de_domiciliarios']
            + (float) $caja['mostrador_efectivo'] + (float) $caja['abonos_fiado_efectivo'] - (float) $caja['devoluciones_en_efectivo'], 2))
        ->toBe((float) $caja['debes_tener']);

    // Lo que entró: hoy, el rango de hoy, la semana por día y cómo te pagaron suman lo mismo.
    $medios = collect($ingresos['por_medio_hoy'])->pluck('total', 'medio')->map(fn ($t) => (float) $t);
    $diaDeHoy = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado'][now()->dayOfWeek];
    expect((float) $ingresos['hoy'])->toBe((float) $c['entro'])
        ->and((float) $ingresos['cifras_hoy']['entro'])->toBe((float) $c['entro'])
        ->and(round($medios->sum(), 2))->toBe((float) $c['entro'])
        ->and($medios['Efectivo'])->toBe((float) $c['efectivo_neto'])
        ->and($medios['Abonos al fiado'])->toBe((float) $c['abonos'])
        ->and((float) $ingresos['hoy_mostrador'])->toBe((float) $c['entro_mostrador'])
        ->and((float) $ingresos['hoy_devuelto'])->toBe((float) $c['devoluciones'])
        ->and((int) $ingresos['ventas_hoy'])->toBe($c['pedidos'] + $c['ventas_mostrador'])
        ->and((float) $ingresos['weekly_income'][$diaDeHoy])->toBe((float) $c['entro'])
        ->and((float) $rango['total'])->toBe((float) $c['entro'])
        ->and(round(collect($rango['por_medio'])->sum('total'), 2))->toBe((float) $c['entro']);

    // «Hoy llevas» del Mostrador va sin lo devuelto de sus ventas.
    expect((float) $mostrador['total'])->toBe((float) $c['vendido_mostrador'])
        ->and((float) $mostrador['devuelto'])->toBe((float) $c['devoluciones_mostrador'])
        ->and((float) $mostrador['total_neto'])->toBe(round((float) $c['vendido_mostrador'] - (float) $c['devoluciones_mostrador'], 2));
});
