<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('la tienda ve sus pedidos en curso con la forma congelada, su historial y sus cifras; otra tienda no', function () {
    $e = Pedidos::armar();
    $nuevo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $enCamino = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $enCamino, 2)->assertOk();
    $e->mover($e->domi, $enCamino, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $entregado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $entregado, 2)->assertOk();
    $e->mover($e->dueno, $entregado, 4, ['pin' => PinDeEntrega::de($entregado)])->assertOk();

    Sanctum::actingAs($e->dueno);
    $r = $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk();
    $porId = collect($r->json('orders'))->keyBy('order_id');
    $congelada = collect(Tiendas::congelada('POST /v1/orders/business'))->keys()->sort()->values()->all();

    expect(array_keys(Tiendas::forma(['business' => $r->json('business'), 'orders' => [$porId[$enCamino]]] + $r->json())))
        ->toBe($congelada)
        ->and($porId->keys()->sort()->values()->all())->toBe([$nuevo, $enCamino, $entregado])
        ->and($porId[$nuevo]['state'])->toBe(1)->and($porId[$enCamino]['state'])->toBe(3)
        ->and($porId[$enCamino]['pide_pin'])->toBeTrue()
        ->and($porId[$enCamino]['domiciliary']['user_id'])->toBe($e->domi->getKey())
        ->and($porId[$entregado]['state'])->toBe(4)->and($porId[$entregado]['payment_state'])->toBe('paid')
        ->and($porId[$nuevo]['methods_id'])->toBe(1);

    $this->getJson('/v1/negocio/pedidos/historial')->assertOk()
        ->assertJsonPath('totales.entregados', 1)->assertJsonPath('totales.vendido_app', 10500)
        ->assertJsonPath('pedidos.data.0.orderSales_id', $entregado);

    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('stats.nuevos', 1)->assertJsonPath('stats.en_curso', 1)->assertJsonPath('stats.venta_hoy', 10500);

    $this->getJson('/v1/negocio/ingresos?business_id='.$e->negocio->id)->assertOk()
        ->assertJsonPath('hoy', 10500)->assertJsonPath('por_medio_hoy.0.medio', 'Efectivo');

    $this->getJson('/v1/negocio/cuanto-te-queda?periodo=mes')->assertOk()
        ->assertJsonPath('pedidos', 1)->assertJsonPath('ventas_app', 10500)->assertJsonPath('gastos', 0);

    [$otroDueno, $otra] = Tiendas::conDueno();
    Sanctum::actingAs($otroDueno);
    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertForbidden();
    $this->getJson("/v1/negocio/pedidos/{$enCamino}/pin")->assertNotFound();
    $this->postJson('/v1/orders/business', ['business_id' => $otra->id])->assertOk()->assertJsonCount(0, 'orders');
});

it('el comprador ve sus pedidos y su PIN, y nadie más ve los suyos', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])->assertOk()
        ->assertJsonPath('orders.0.order_id', $id)->assertJsonPath('orders.0.state', 1)
        ->assertJsonPath('orders.0.delivery_type', 'delivery')->assertJsonPath('orders.0.business.business_id', $e->negocio->id);
    $this->getJson("/v1/orders/{$id}/pin")->assertOk()->assertJsonPath('data.pin', null);

    $otro = Personas::con(1);
    Sanctum::actingAs($otro);
    $this->getJson("/v1/orders/{$id}/pin")->assertNotFound();
    $this->putJson("/v1/orders/{$id}/cancel")->assertForbidden();
});
