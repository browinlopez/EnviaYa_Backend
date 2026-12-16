<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function ubicaDomi(int $courierId, int $saleId, float $lat, float $lng): void
{
    DB::table('courier_location_history')->insert([
        'courier_id' => $courierId,
        'sale_id' => $saleId,
        'latitude' => $lat,
        'longitude' => $lng,
        'status' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('la torre trae el pedido en ruta cuyo domiciliario comparte ubicación, con moto y destino', function () {
    $e = Pedidos::armar();
    $enRuta = Flota::despachado($e);
    $courierId = Flota::domiId($e->domi);
    ubicaDomi($courierId, $enRuta, 4.65, -74.1);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson('/v1/admin/orders/torre-de-control')->assertOk()->json();

    $fila = collect($r['orders'])->firstWhere('order_id', $enRuta);
    expect($fila)->not->toBeNull()
        ->and((float) $fila['courier_lat'])->toEqual(4.65)
        ->and((float) $fila['courier_lng'])->toEqual(-74.1)
        ->and($fila['domiciliary_id'])->toBe($courierId)
        ->and($fila['minutes'])->toBeGreaterThanOrEqual(0)
        ->and($fila)->toHaveKeys(['business_name', 'dest_lat', 'dest_lng', 'seen_at'])
        ->and($r['center'])->not->toBeNull()
        ->and((float) $r['center']['lat'])->toEqual(4.65);
});

it('no trae al que reparte pero no comparte su ubicación', function () {
    $e = Pedidos::armar();
    Flota::despachado($e); // en camino, pero sin ubicación sembrada

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson('/v1/admin/orders/torre-de-control')->assertOk()->json();

    expect($r['orders'])->toBe([])->and($r['center'])->toBeNull();
});

it('acota por negocio y por ciudad', function () {
    $e = Pedidos::armar();
    $enRuta = Flota::despachado($e);
    ubicaDomi(Flota::domiId($e->domi), $enRuta, 4.65, -74.1);
    DB::table('businesses')->where('id', $e->negocio->id)->update(['municipality_id' => 7]);

    Sanctum::actingAs(Personas::con(4));
    $hay = fn (string $qs) => collect(
        $this->getJson('/v1/admin/orders/torre-de-control'.$qs)->assertOk()->json('orders')
    )->firstWhere('order_id', $enRuta);

    expect($hay("?business_id={$e->negocio->id}"))->not->toBeNull()
        ->and($hay('?business_id=999999'))->toBeNull()
        ->and($hay('?municipality_id=7'))->not->toBeNull()
        ->and($hay('?municipality_id=8'))->toBeNull();
});
