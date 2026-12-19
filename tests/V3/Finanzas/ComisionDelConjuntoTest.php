<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

function v3()
{
    return DB::connection('pgsql_v3');
}

function conjuntoParaDireccion(int $addressId): int
{
    $complexId = (int) v3()->table('residential_complexes')->insertGetId([
        'name' => 'Conjunto QA', 'address' => 'Calle 1 # 2-3',
        'towers_count' => 1, 'apartments_per_tower' => 1,
    ]);
    $towerId = (int) v3()->table('complex_towers')->insertGetId(['complex_id' => $complexId, 'code' => 'T1']);
    $unitId = (int) v3()->table('complex_units')->insertGetId([
        'complex_id' => $complexId, 'tower_id' => $towerId, 'unit_code' => '101',
    ]);
    v3()->table('user_addresses')->where('id', $addressId)
        ->update(['complex_id' => $complexId, 'complex_unit_id' => $unitId]);

    return $complexId;
}

function buyerDe(int $userId): int
{
    return (int) v3()->table('buyers')->where('user_id', $userId)->value('id');
}

/** @return object{complex_id: ?int, complex_fee: float, delivery_fee: float} */
function ultimaVentaDe(int $buyerId): object
{
    $v = v3()->table('sales')->where('buyer_id', $buyerId)->orderByDesc('id')
        ->first(['complex_id', 'complex_fee', 'delivery_fee']);

    return (object) [
        'complex_id' => $v->complex_id !== null ? (int) $v->complex_id : null,
        'complex_fee' => (float) $v->complex_fee,
        'delivery_fee' => (float) $v->delivery_fee,
    ];
}

// Apagada no hay comisión, pero el pedido sigue diciendo a qué conjunto fue: lo usan los reportes.
it('apagado, el pedido guarda el conjunto pero no congela comisión', function () {
    $p = Pedidos::armar();
    $complexId = conjuntoParaDireccion((int) $p->direccion->id);

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    $v = ultimaVentaDe(buyerDe((int) $p->vecino->getKey()));
    expect((int) $v->complex_id)->toBe($complexId)
        ->and($v->complex_fee)->toBe(0.0);
});

it('encendido, el primer pedido de un conjunto congela el 3% de la tarifa base', function () {
    Ajustes::guardar(['operacion.comision_conjunto_activa' => true], null);

    $p = Pedidos::armar();
    $complexId = conjuntoParaDireccion((int) $p->direccion->id);

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    $v = ultimaVentaDe(buyerDe((int) $p->vecino->getKey()));
    expect($v->complex_id)->toBe($complexId)
        ->and($v->delivery_fee)->toBeGreaterThan(0.0)
        ->and($v->complex_fee)->toBe(round($v->delivery_fee * 0.03, 2));
});

it('el tramo sube al 4% cuando el conjunto ya tiene volumen en la ventana', function () {
    Ajustes::guardar([
        'operacion.comision_conjunto_activa' => true,
        'operacion.comision_conjunto_ventana_dias' => 1,
        'operacion.comision_conjunto_umbral_medio' => 0,
    ], null);

    $p = Pedidos::armar();
    conjuntoParaDireccion((int) $p->direccion->id);
    $buyerId = buyerDe((int) $p->vecino->getKey());

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();
    $primera = ultimaVentaDe($buyerId);
    expect($primera->complex_fee)->toBe(round($primera->delivery_fee * 0.03, 2));

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();
    $segunda = ultimaVentaDe($buyerId);
    expect($segunda->complex_fee)->toBe(round($segunda->delivery_fee * 0.04, 2));
});
