<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

function conjuntoEnDireccion(int $addressId): int
{
    $cx = DB::connection('pgsql_v3');
    $complexId = (int) $cx->table('residential_complexes')->insertGetId([
        'name' => 'Conjunto Reporte', 'address' => 'Calle 9 # 8-7',
        'towers_count' => 1, 'apartments_per_tower' => 1,
    ]);
    $towerId = (int) $cx->table('complex_towers')->insertGetId(['complex_id' => $complexId, 'code' => 'T1']);
    $unitId = (int) $cx->table('complex_units')->insertGetId([
        'complex_id' => $complexId, 'tower_id' => $towerId, 'unit_code' => '101',
    ]);
    $cx->table('user_addresses')->where('id', $addressId)
        ->update(['complex_id' => $complexId, 'complex_unit_id' => $unitId]);

    return $complexId;
}

it('el reporte por conjunto suma la comisión congelada de los pedidos entregados', function () {
    Ajustes::guardar(['operacion.comision_conjunto_activa' => true], null);

    $e = Pedidos::armar();
    $complexId = conjuntoEnDireccion((int) $e->direccion->id);
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);

    $venta = DB::connection('pgsql_v3')->table('sales')->where('id', $entregado)
        ->first(['complex_fee', 'delivery_fee']);

    Sanctum::actingAs(Personas::con(4));
    $r = test()->getJson('/v1/admin/reports/complexes?'.http_build_query([
        'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(),
    ]))->assertOk()->json();

    expect($r['totals']['complexes'])->toBe(1)
        ->and($r['totals']['delivered'])->toBe(1)
        ->and((float) $venta->complex_fee)->toEqual(round((float) $venta->delivery_fee * 0.03, 2))
        ->and((float) $r['totals']['commission'])->toEqual((float) $venta->complex_fee)
        ->and($r['complexes'][0]['complex_id'])->toBe($complexId)
        ->and((int) $r['complexes'][0]['delivered'])->toBe(1)
        ->and((int) $r['complexes'][0]['buyers'])->toBe(1);
});

it('apagada la comisión, el conjunto aparece con volumen pero comisión en cero', function () {
    $e = Pedidos::armar();
    conjuntoEnDireccion((int) $e->direccion->id);
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);

    Sanctum::actingAs(Personas::con(4));
    $r = test()->getJson('/v1/admin/reports/complexes?'.http_build_query([
        'from' => now()->subDay()->toDateString(), 'to' => now()->addDay()->toDateString(),
    ]))->assertOk()->json();

    expect($r['totals']['delivered'])->toBe(1)
        ->and((float) $r['totals']['commission'])->toEqual(0.0);
});
