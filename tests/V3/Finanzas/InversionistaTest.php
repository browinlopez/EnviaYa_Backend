<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Una ciudad sola para la prueba: la tienda, el vecino y su conjunto; un entregado y un cancelado.
function ciudadDelInversionista(): object
{
    config(['inversionista.ver_ingresos' => true]);
    $m = (int) DB::table('municipalities')->whereNotIn('id', DB::table('businesses')->whereNotNull('municipality_id')
        ->select('municipality_id'))->orderBy('id')->value('id');

    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['municipality_id' => $m]);
    DB::table('user_addresses')->where('id', $e->direccion->id)->update(['municipality_id' => $m]);
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);
    $cancelado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->vecino);
    test()->putJson("/v1/orders/{$cancelado}/cancel")->assertOk();

    $c = Conjunto::armar(['municipality_id' => $m]);
    $c->direccion($e->vecino, '1', '101');

    return (object) ['e' => $e, 'm' => $m, 'c' => $c, 'entregado' => $entregado,
        'venta' => DB::table('sales')->where('id', $entregado)->first(['total', 'delivery_fee', 'courier_fee', 'platform_fee'])];
}

function delInversionista(object $d, string $modulo, array $extra = []): array
{
    Sanctum::actingAs(Personas::con(7));

    return test()->getJson("/v1/inversionista/{$modulo}?".http_build_query($extra + [
        'municipality_id' => $d->m, 'desde' => now()->subDay()->toDateString(), 'hasta' => now()->addDay()->toDateString(),
    ]))->assertOk()->json();
}

it('el resumen cuenta negocios, compradores, pedidos entregados y ventas de la ciudad', function () {
    $d = ciudadDelInversionista();
    $c = delInversionista($d, 'resumen')['cifras'];

    expect($c['negocios_activos'])->toMatchArray(['valor' => 1, 'con_pedidos' => 1])
        ->and($c['usuarios_registrados'])->toMatchArray(['valor' => 1, 'nuevos' => 1])
        ->and($c['pedidos']['valor'])->toBe(1)
        ->and((float) $c['ventas']['valor'])->toEqual((float) $d->venta->total);

    $tienda = collect(delInversionista($d, 'resumen')['por_tipo'])->firstWhere('id', 1);
    expect($tienda)->toMatchArray(['negocios' => 1, 'pedidos' => 1, 'participacion_pedidos' => 100]);
});

it('negocios, usuarios y conjuntos salen de businesses, users y complex_unit_memberships', function () {
    $d = ciudadDelInversionista();
    $n = delInversionista($d, 'negocios');
    $u = delInversionista($d, 'usuarios')['cifras'];

    expect($n['actividad']['activos']['valor'])->toBe(1)
        ->and($n['actividad']['con_ventas']['valor'])->toBe(1)
        ->and(collect($n['arranque']['tramos'])->firstWhere('clave', 'semana')['negocios'])->toBe(1)
        ->and($u['registrados']['valor'])->toBe(1)
        ->and($u['activos']['valor'])->toBe(1)
        ->and($u['en_conjuntos'])->toMatchArray(['valor' => 1, 'porcentaje' => 100]);

    // Como `buyer_complex`, la residencia cerrada sigue contando (ADR-008, hecho 12).
    DB::table('user_addresses')->where('user_id', $d->e->vecino->getKey())->whereNotNull('complex_id')->update(['status' => 0]);
    DB::table('complex_unit_memberships')->where('user_id', $d->e->vecino->getKey())->update(['ended_at' => now()]);
    expect(delInversionista($d, 'usuarios')['cifras']['en_conjuntos']['valor'])->toBe(1)
        ->and(delInversionista($d, 'usuarios', ['municipality_id' => $d->m + 1])['cifras']['registrados']['valor'])->toBe(0);
});

it('la expansión arma la fila de la ciudad con negocios, conjunto, residente, pedido y comprador', function () {
    $d = ciudadDelInversionista();
    $x = delInversionista($d, 'expansion');
    $fila = collect($x['por_ciudad'])->firstWhere('municipality_id', $d->m);

    expect($fila)->toMatchArray(['negocios' => 1, 'conjuntos' => 1, 'residentes' => 1, 'pedidos' => 1, 'compradores' => 1])
        ->and((float) $fila['ventas'])->toEqual((float) $d->venta->total)
        ->and($x['resumen']['ciudades_con_negocios'])->toBe(1)
        ->and(collect(delInversionista($d, 'opciones')['ciudades'])->pluck('id'))->toContain($d->m);
});

it('operación e ingresos leen la flota y la plata de la venta entregada', function () {
    $d = ciudadDelInversionista();
    $o = delInversionista($d, 'operacion');
    $i = delInversionista($d, 'ingresos')['cifras'];

    expect($o['cifras']['entregados']['valor'])->toBe(1)
        ->and($o['cifras']['pedidos_hechos']['valor'])->toBe(2)
        ->and($o['cifras']['domiciliarios_activos']['valor'])->toBe(1)
        ->and($o['flota'])->toBe(['habilitados' => 1, 'disponibles' => 1])
        ->and((float) $i['ventas']['valor'])->toEqual((float) $d->venta->total)
        ->and((float) $i['domicilios']['valor'])->toEqual((float) $d->venta->delivery_fee)
        ->and((float) $i['pago_domiciliarios']['valor'])->toEqual((float) $d->venta->courier_fee)
        ->and((float) $i['comisiones']['valor'])->toEqual((float) $d->venta->platform_fee);
});

it('el informe se descarga y nadie fuera del rol 7 entra', function () {
    $d = ciudadDelInversionista();
    Sanctum::actingAs(Personas::con(7));
    $r = $this->get('/v1/inversionista/informe?municipality_id='.$d->m)->assertOk();
    expect((string) $r->headers->get('content-disposition'))->toContain('.xlsx');

    Sanctum::actingAs($d->e->dueno);
    $this->getJson('/v1/inversionista/resumen')->assertForbidden();
});
