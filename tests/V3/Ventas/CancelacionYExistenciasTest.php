<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\Inventario\InventarioV3;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('el comprador cancela en 1: suelta lo apartado, anula el pago y responde la forma congelada', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)])->assertCreated()->json('order.order_id');
    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe(4.0);

    Sanctum::actingAs($e->vecino);
    $r = $this->putJson("/v1/orders/{$id}/cancel", ['motivo' => 'Me equivoqué'])->assertOk();

    $congelada = collect(Tiendas::congelada('PUT /v1/orders/{id}/cancel'))->keys()
        ->reject(fn ($k) => str_starts_with($k, 'order.domiciliary.'))->sort()->values()->all();
    expect(array_keys(Tiendas::forma($r->json())))->toEqualCanonicalizing([...$congelada, 'order.domiciliary'])
        ->and($r->json('order.state'))->toBe(OrdersSales::CANCELADO)
        ->and(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'cancelled', 'fulfillment' => 'cancelled'])
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0)
        ->and($e->arroz->fresh()->amount)->toBe(10)
        ->and(DB::table('inventory_reservations')->where('sale_id', $id)->value('status'))->toBe('released')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('sales')->where('id', $id)->first(['cancellation_reason', 'cancelled_by']))
        ->toEqual((object) ['cancellation_reason' => 'Me equivoqué', 'cancelled_by' => $e->vecino->getKey()])
        ->and(DB::table('sale_status_history')->where('sale_id', $id)->orderBy('id')->pluck('status')->all())
        ->toBe(['pending', 'cancelled']);

    $this->putJson("/v1/orders/{$id}/cancel")->assertStatus(422);
});

it('la tienda cancela en 2 con motivo; el comprador ya no puede y otra tienda no lo ve', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertStatus(422);

    [$otroDueno] = Tiendas::conDueno();
    Sanctum::actingAs($otroDueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'No es mío'])->assertNotFound();
    $e->mover($otroDueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertForbidden();

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Se acabó el arroz'])->assertOk()
        ->assertJsonPath('motivo', 'Se acabó el arroz')->assertJsonPath('order.state', 5);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Otra vez'])->assertStatus(409);

    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'cancelled', 'fulfillment' => 'cancelled'])
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0)
        ->and(DB::table('sales')->where('id', $id)->first(['cancellation_reason', 'cancelled_by']))
        ->toEqual((object) ['cancellation_reason' => 'Se acabó el arroz', 'cancelled_by' => $e->dueno->getKey()]);

    // Sin cancelar no hay motivo, y la base no acepta uno suelto.
    $otro = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    expect(fn () => DB::transaction(fn () => DB::table('sales')->where('id', $otro)->update(['cancellation_reason' => 'x'])))->toThrow(QueryException::class);
});

it('como hoy, dos vecinos piden la última unidad y los dos pasan; entregados, el saldo queda en -1', function () {
    $e = Pedidos::armar();
    $ultima = Surtido::oferta($e->negocio, 2000, 1);
    $otra = Pedidos::armar();
    $otra->negocio = $e->negocio;

    $uno = (int) $e->pedir([Pedidos::unidades($ultima->product_id, 1)])->assertCreated()->json('order.order_id');
    $dos = (int) $otra->pedir([Pedidos::unidades($ultima->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');

    // Lo vendible queda en -1: el dueño lo ve en `amount` y en la vista.
    expect((float) Surtido::saldo($ultima)->reserved)->toBe(2.0)->and((float) Surtido::saldo($ultima)->on_hand)->toBe(1.0)
        ->and($ultima->fresh()->amount)->toBe(-1)
        ->and((float) DB::table('v_inventory_availability')->where('business_product_id', $ultima->id)->value('sellable_available'))
        ->toBe(-1.0);

    // Cancelar uno suelta lo suyo; pedirlo otra vez vuelve a pasar.
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$uno}/cancel")->assertOk();
    expect((float) Surtido::saldo($ultima)->reserved)->toBe(1.0)->and($ultima->fresh()->amount)->toBe(0);
    $tres = (int) $e->pedir([Pedidos::unidades($ultima->product_id, 1)])->assertCreated()->json('order.order_id');

    $e->mover($e->dueno, $dos, 2)->assertOk();
    $e->mover($e->dueno, $dos, 4, ['pin' => PinDeEntrega::de($dos)])->assertOk();
    $e->mover($e->dueno, $tres, 2)->assertOk();
    $e->mover($e->domi, $tres, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $tres, 4, ['pin' => PinDeEntrega::de($tres)])->assertOk();

    expect((float) Surtido::saldo($ultima)->on_hand)->toBe(-1.0)->and((float) Surtido::saldo($ultima)->reserved)->toBe(0.0)
        ->and($ultima->fresh()->amount)->toBe(-1);

    // «Tengo 4» desde el negativo deja 4 libres, con una entrada.
    app(InventarioV3::class)->ajustarA($ultima->fresh(), 4, null);
    expect((float) Surtido::saldo($ultima)->on_hand)->toBe(4.0)->and($ultima->fresh()->amount)->toBe(4);
});

it('una oferta sin existencias registradas también se pide; el saldo nace en el pedido', function () {
    $e = Pedidos::armar();
    $nueva = Surtido::oferta($e->negocio, 1500, 0);

    $e->pedir([Pedidos::unidades($nueva->product_id, 2)])->assertCreated();
    expect((float) Surtido::saldo($nueva)->reserved)->toBe(2.0)->and($nueva->fresh()->amount)->toBe(-2);
});

it('no despacha lo que falta por pesar y el pesaje ajusta línea y reserva sin cambiar lo cobrado', function () {
    $e = Pedidos::armar();
    $r = $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]])
        ->assertCreated();
    $id = (int) $r->json('order.order_id');
    $total = $r->json('order.total');
    $linea = DB::table('sale_items')->where('sale_id', $id)->first();

    expect($r->json('order.weighing_state'))->toBe(OrdersSales::POR_PESAR)
        ->and($r->json('order.details.0.sale_unit'))->toBe('libra')
        ->and($r->json('order.details.0.qty_requested'))->toBe('1.500')
        ->and($r->json('order.details.0.unit_price'))->toBe('9000.00')
        ->and($r->json('order.details.0.line_total'))->toBe('13500.00')
        ->and((float) $linea->quantity)->toBe(750.0)
        ->and((float) Surtido::saldo($e->queso)->reserved)->toBe(750.0);

    // Aceptado por pesar: sigue `pending` (sus líneas cambian) y la app lo ve en preparación.
    $e->mover($e->dueno, $id, 2)->assertOk()->assertJsonPath('order.state', 2);
    expect(Pedidos::enLaV3($id)->status)->toBe('pending');
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertStatus(422)->assertJsonPath('reason', 'falta_pesaje');

    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/pedidos/pesaje', [
        'order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 1.6]],
    ])->assertOk()->assertJsonPath('data.weighing_state', OrdersSales::PESADO)
        ->assertJsonPath('data.details.0.qty_final', '1.600')
        ->assertJsonPath('data.total', $total);

    $pesada = DB::table('sale_items')->where('id', $linea->id)->first();
    expect((float) $pesada->quantity)->toBe(800.0)->and($pesada->line_total)->toBe('13500.00')
        ->and($pesada->weighed_by)->toBe($e->dueno->getKey())
        ->and((float) Surtido::saldo($e->queso)->reserved)->toBe(800.0)
        ->and(DB::table('inventory_reservations')->where('sale_item_id', $linea->id)->orderBy('id')->pluck('status')->all())
        ->toBe(['released', 'active'])
        ->and(Pedidos::enLaV3($id)->status)->toBe('confirmed');

    $this->putJson('/v1/negocio/pedidos/pesaje', [
        'order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 1.6]],
    ])->assertStatus(409);

    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    expect((float) Surtido::saldo($e->queso)->on_hand)->toBe(2200.0);
});
