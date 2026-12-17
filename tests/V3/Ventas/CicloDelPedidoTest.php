<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('cotiza con el precio del servidor, sin crear nada', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->vecino);

    $r = $this->postJson('/v1/orders/cotizar', [
        'busines_id' => $e->negocio->id,
        'address_id' => $e->direccion->id,
        'products' => [Pedidos::unidades($e->arroz->product_id, 2), ['product_id' => 999999999, 'amount' => 1]],
    ])->assertOk();

    expect((float) $r->json('subtotal'))->toBe(7000.0)
        ->and((float) $r->json('total'))->toBe(7000.0 + (float) $r->json('domicilio'))
        ->and($r->json('no_estan'))->toBe([999999999])
        ->and($r->json('reparte'))->toBeTrue()
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('crea el pedido con venta, línea, dirección, entrega, pago pendiente y reserva; el reintento no duplica', function () {
    $e = Pedidos::armar();
    $clave = (string) Str::uuid();

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], ['cash_tendered' => 50000], ['Idempotency-Key' => $clave])
        ->assertCreated();
    $id = (int) $r->json('order.order_id');

    $congelada = collect(Tiendas::congelada('POST /v1/orders/orders'))->keys()->sort()->values()->all();
    expect(array_keys(Tiendas::forma($r->json())))->toBe($congelada)
        ->and($r->json('order.state'))->toBe(OrdersSales::NUEVO)
        ->and($r->json('order.total'))->toBe(number_format(10500 + (float) DB::table('sales')->where('id', $id)->value('delivery_fee'), 2, '.', ''))
        ->and($r->json('order.details.0.unit_price'))->toBe('3500.00')
        ->and($r->json('order.delivery_address.address_id'))->toBe((int) $e->direccion->id);

    $venta = DB::table('sales')->where('id', $id)->first();
    expect($venta->status)->toBe('pending')->and($venta->channel)->toBe('app')
        ->and($venta->fulfillment_type)->toBe('delivery')
        ->and(DB::table('sale_addresses')->where('sale_id', $id)->value('user_address_id'))->toBe($e->direccion->id)
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('status'))->toBe('pending')
        ->and(DB::table('payments')->where('sale_id', $id)->first(['status', 'payment_method_id', 'cash_tendered']))
        ->toEqual((object) ['status' => 'pending', 'payment_method_id' => 1, 'cash_tendered' => '50000.00'])
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(3.0)
        ->and($e->arroz->fresh()->amount)->toBe(7);

    $otra = $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], ['cash_tendered' => 50000], ['Idempotency-Key' => $clave])
        ->assertCreated();
    expect($otra->json('order.order_id'))->toBe($id)
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(1);
});

it('recorre 1 → 2 → 3 → 4 escribiendo venta y entrega, con el PIN derivado y el cobro en efectivo', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');

    $e->mover($e->dueno, $id, 2)->assertOk()->assertJsonPath('order.state', 2);
    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'confirmed', 'fulfillment' => 'pending']);

    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk()->assertJsonPath('order.state', 3);
    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'confirmed', 'fulfillment' => 'dispatched']);

    // El vecino ve su PIN; en la base solo queda la huella con clave.
    Sanctum::actingAs($e->vecino);
    $pin = $this->getJson("/v1/orders/{$id}/pin")->assertOk()->json('data.pin');
    $huella = DB::table('sale_fulfillments')->where('sale_id', $id)->value('delivery_pin_hash');
    // No se mira si la huella «contiene» el PIN: 3 dígitos salen por azar en 64 hexadecimales (≈1 de 70).
    expect($pin)->toBe(PinDeEntrega::de($id))->and($huella)->not->toBe($pin)
        ->and($huella)->toBe(PinDeEntrega::huella($id, $pin))->and($huella)->not->toBe(hash('sha256', $pin));

    $malo = str_pad((string) (((int) $pin + 1) % 1000), 3, '0', STR_PAD_LEFT);
    $e->mover($e->domi, $id, 4, ['pin' => $malo])->assertStatus(422)->assertJsonPath('reason', 'pin_incorrecto');
    expect(Pedidos::enLaV3($id)->status)->toBe('confirmed')
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('pin_attempts'))->toBe(1);

    $e->mover($e->domi, $id, 4, ['pin' => $pin, 'paga_con' => 20000])->assertOk()->assertJsonPath('order.state', 4);
    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'completed', 'fulfillment' => 'fulfilled'])
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded')
        ->and(DB::table('cash_movements')->where('sale_id', $id)->value('type'))->toBe('collection')
        ->and((float) Surtido::saldo($e->arroz)->on_hand)->toBe(8.0)
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);

    // El historial lo escribe el trigger, uno por cambio de `sales.status`.
    expect(DB::table('sale_status_history')->where('sale_id', $id)->orderBy('id')->pluck('status')->all())
        ->toBe(['pending', 'confirmed', 'completed']);
});

it('la venta completada no se edita', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);

    expect(fn () => DB::transaction(fn () => DB::table('sales')->where('id', $id)->update(['delivery_fee' => 1])))
        ->toThrow(QueryException::class, 'Terminal sale is immutable');
    expect(fn () => DB::transaction(fn () => DB::table('sale_items')->where('sale_id', $id)->update(['quantity' => 5])))
        ->toThrow(QueryException::class);
});

it('6: el domiciliario no pudo entregar y la tienda recibe la devolución, que cancela y suelta lo apartado', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();

    Sanctum::actingAs($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    expect(Pedidos::enLaV3($id)->fulfillment)->toBe('arrived')
        ->and(OrdersSales::find($id)->state)->toBe(OrdersSales::EN_CAMINO);

    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertCreated()
        ->assertJsonPath('data.state', 6);
    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'confirmed', 'fulfillment' => 'failed'])
        ->and(OrdersSales::find($id)->state)->toBe(OrdersSales::DEVOLVIENDO)
        ->and(DB::table('delivery_issues')->where('sale_id', $id)->value('reason'))->toBe('no_contesta');

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertOk();
    expect(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'cancelled', 'fulfillment' => 'failed'])
        ->and(OrdersSales::find($id)->state)->toBe(OrdersSales::CANCELADO)
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0)
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('delivery_issues')->where('sale_id', $id)->value('return_received_at'))->not->toBeNull()
        ->and(DB::table('sales')->where('id', $id)->first(['cancellation_reason', 'cancelled_by']))
        ->toEqual((object) ['cancellation_reason' => 'No entregado: El cliente no contesta', 'cancelled_by' => $e->dueno->getKey()]);
});

it('el domiciliario ve en su lista lo que hay por tomar en sus tiendas y lo toma él mismo', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();

    Sanctum::actingAs($e->domi);
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()
        ->assertJsonPath('resumen.por_tomar', 1)->assertJsonPath('orders.0.order_id', $id)
        ->assertJsonPath('orders.0.delivery_address', null);

    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()
        ->assertJsonPath('resumen.por_tomar', 0)->assertJsonPath('resumen.en_camino', 1)
        ->assertJsonPath('orders.0.delivery_address.address_id', $e->direccion->id);

    // Otro domiciliario no puede marcar la entrega de un pedido que no lleva.
    $otro = Personas::con(3);
    $e->mover($otro, $id, 4)->assertForbidden();
});
