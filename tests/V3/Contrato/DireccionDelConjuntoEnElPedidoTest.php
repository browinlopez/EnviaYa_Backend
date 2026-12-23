<?php

use App\Models\User\UserAddress;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El ticket de un residente dice el conjunto y su portería, no la dirección escrita a mano.
it('el pedido de un residente trae el nombre y la dirección de su conjunto', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['latitude' => null, 'longitude' => null]);
    $conjunto = Conjunto::armar(['name' => 'Alameda del Río', 'address' => 'Calle 114 # 43-204']);
    $vecino = Personas::con(1);
    $direccion = $conjunto->direccion($vecino, '3', '502');
    $oferta = Surtido::oferta($negocio, 10000, 100);

    Sanctum::actingAs($vecino);
    test()->postJson('/v1/orders/orders', [
        'user_id' => $vecino->getKey(), 'busines_id' => $negocio->id, 'address_id' => $direccion->id,
        'methods_id' => 1, 'products' => [['product_id' => $oferta->product_id, 'amount' => 1]],
    ])->assertCreated();

    Sanctum::actingAs($dueno);
    $pedido = test()->postJson('/v1/orders/business', ['business_id' => $negocio->id])->assertOk()->json('orders.0')
        ?? test()->postJson('/v1/orders/business', ['business_id' => $negocio->id])->json('0');

    expect(data_get($pedido, 'delivery_address.complex'))
        ->toBe(['name' => 'Alameda del Río', 'address' => 'Calle 114 # 43-204'])
        ->and(data_get($pedido, 'delivery_address.tower'))->toBe('3')
        ->and(data_get($pedido, 'delivery_address.apartment'))->toBe('502');
});

it('sin conjunto, `complex` sale null', function () {
    [$dueno, $negocio] = Tiendas::conDueno(['latitude' => null, 'longitude' => null]);
    $vecino = Personas::con(1);
    $direccion = UserAddress::create(['user_id' => $vecino->getKey(), 'address' => 'Carrera 1 # 2-3', 'state' => 1]);
    $oferta = Surtido::oferta($negocio, 10000, 100);

    Sanctum::actingAs($vecino);
    test()->postJson('/v1/orders/orders', [
        'user_id' => $vecino->getKey(), 'busines_id' => $negocio->id, 'address_id' => $direccion->id,
        'methods_id' => 1, 'products' => [['product_id' => $oferta->product_id, 'amount' => 1]],
    ])->assertCreated();

    Sanctum::actingAs($dueno);
    $r = test()->postJson('/v1/orders/business', ['business_id' => $negocio->id])->assertOk();
    $pedido = $r->json('orders.0') ?? $r->json('0');

    expect(data_get($pedido, 'delivery_address'))->toHaveKey('complex')
        ->and(data_get($pedido, 'delivery_address.complex'))->toBeNull();
});
