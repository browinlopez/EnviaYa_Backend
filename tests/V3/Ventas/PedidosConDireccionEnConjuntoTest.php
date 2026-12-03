<?php

declare(strict_types=1);

use App\Models\User\UserAddress;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Con dos pedidos o más, leer torre y apto sin precargar la unidad es carga perezosa y da 500.
it('las listas de pedidos traen torre y apto de una dirección en conjunto sin carga perezosa', function () {
    $e = Pedidos::armar();
    $conjunto = Conjunto::armar();
    $e->direccion = UserAddress::create([
        'user_id' => $e->vecino->getKey(), 'address' => 'Calle 80 # 10-20', 'complex_id' => $conjunto->id,
        'tower' => '3', 'apartment' => '402', 'latitude' => Tiendas::LAT + 0.005, 'longitude' => Tiendas::LNG,
        'state' => 1,
    ]);
    $uno = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $dos = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->dueno);
    $tienda = collect($this->getJson('/v1/negocio/pedidos?business_id='.$e->negocio->id)->assertOk()->json('orders'));

    foreach ([$uno, $dos] as $id) {
        $e->mover($e->dueno, $id, 2)->assertOk();
        $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    }
    Sanctum::actingAs($e->domi);
    $domi = collect($this->getJson('/v1/domiciliaries/pedidos')->assertOk()->json('orders'));

    expect($tienda->pluck('order_id')->sort()->values()->all())->toBe([$uno, $dos])
        ->and($tienda->pluck('delivery_address.tower')->unique()->all())->toBe(['3'])
        ->and($tienda->pluck('delivery_address.apartment')->unique()->all())->toBe(['402'])
        ->and($domi->pluck('delivery_address.apartment')->unique()->all())->toBe(['402']);
});
