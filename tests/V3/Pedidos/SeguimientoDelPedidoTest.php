<?php

declare(strict_types=1);

use App\Events\OrderStatusUpdated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// La ficha del pedido cuenta el pago, la historia con autor, la cancelación, el chat y los avisos.

function avisosDe(int $userId, int $pedido): array
{
    return DB::table('notifications')->where('user_id', $userId)
        ->where('data->order_id', (string) $pedido)->pluck('type')->all();
}

it('la ficha trae el pago con su medio, referencia de Bold, comisión y devolución', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);
    // El pago ya escrito no cambia de identidad (guard_payment): se siembra uno de Bold aparte.
    $pagoId = DB::table('payments')->insertGetId([
        'sale_id' => $id, 'business_id' => $e->negocio->id, 'payment_method_id' => 5, 'payment_form_id' => 2,
        'provider' => 'bold', 'provider_payment_id' => 'BOLD-123', 'amount' => 5000, 'currency' => 'COP',
        'status' => 'succeeded', 'paid_at' => now(), 'idempotency_key' => 'p-'.$id, 'gateway_fee' => 990,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $pago = (object) ['id' => $pagoId];
    DB::table('payment_refunds')->insert([
        'payment_id' => $pago->id, 'amount' => 1000, 'status' => 'pending', 'idempotency_key' => 'r-'.$pago->id,
        'reason' => 'Prueba', 'created_at' => now(),
    ]);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/orders/{$id}")->assertOk()->json();

    $p = collect($r['pagos'])->firstWhere('id', $pago->id);
    expect($p['medio'])->toBe('QR de Bold')
        ->and($p['provider_payment_id'])->toBe('BOLD-123')
        ->and($p['gateway_fee'])->toEqual(990)
        ->and($p['devoluciones'])->toHaveCount(1)
        ->and($p['devoluciones'][0]['status'])->toBe('pending')
        ->and($r)->toHaveKeys(['delivery_subsidy', 'historial', 'chat_id', 'avisos', 'cancelacion']);
});

it('la historia dice quién canceló y por qué, y la reasignación con su autor', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $central = Personas::con(4);
    Sanctum::actingAs($central);

    $otro = Flota::otroDomi($e->negocio);
    $this->postJson("/v1/admin/orders/{$id}/asignar-domiciliario", ['domiciliary_id' => Flota::domiId($otro)])->assertOk();
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5, 'motivo' => 'Tienda cerrada'])->assertOk();

    $r = $this->getJson("/v1/admin/orders/{$id}")->assertOk()->json();

    expect($r['cancelacion']['motivo'])->toBe('Tienda cerrada')
        ->and($r['cancelacion']['por'])->toBe($central->name);
    $que = collect($r['historial'])->pluck('que')->implode(' | ');
    expect($que)->toContain('Pedido creado')->toContain('reasignado')->toContain('Pedido cancelado');
    $reasignado = collect($r['historial'])->first(fn ($h) => str_contains($h['que'], 'reasignado'));
    expect($reasignado['por'])->toBe($central->name);
    // Los avisos del pedido salen en la ficha, con a quién iban.
    expect(collect($r['avisos'])->pluck('para')->unique()->values()->all())->toContain('cliente')->toContain('domiciliario');
});

it('reasignar avisa al nuevo, al anterior, a la tienda y emite el evento en vivo', function () {
    Event::fake([OrderStatusUpdated::class]);
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $otro = Flota::otroDomi($e->negocio);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/asignar-domiciliario", ['domiciliary_id' => Flota::domiId($otro)])->assertOk();

    expect(avisosDe((int) $otro->user_id, $id))->toContain('entrega_asignada')
        ->and(avisosDe((int) $e->domi->user_id, $id))->toContain('entrega_reasignada')
        ->and(avisosDe((int) $e->dueno->user_id, $id))->toContain('pedido_movido_por_la_central')
        ->and(avisosDe((int) $e->vecino->user_id, $id))->toContain('pedido_reasignado');
    Event::assertDispatched(OrderStatusUpdated::class, fn ($ev) => (int) $ev->order->id === $id);
});

it('devolver a la tienda avisa al domiciliario y a la tienda, y emite el evento', function () {
    Event::fake([OrderStatusUpdated::class]);
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 2, 'motivo' => 'Se varó'])->assertOk();

    expect(avisosDe((int) $e->domi->user_id, $id))->toContain('entrega_reasignada')
        ->and(avisosDe((int) $e->dueno->user_id, $id))->toContain('pedido_movido_por_la_central');
    Event::assertDispatched(OrderStatusUpdated::class);
});

it('aceptar desde la central avisa al cliente y a la tienda', function () {
    Event::fake([OrderStatusUpdated::class]);
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 2])->assertOk();

    expect(avisosDe((int) $e->vecino->user_id, $id))->toContain('pedido_aceptado')
        ->and(avisosDe((int) $e->dueno->user_id, $id))->toContain('pedido_movido_por_la_central');
    Event::assertDispatched(OrderStatusUpdated::class);
});

it('buscar «#N» encuentra ese pedido y solo ese', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4));
    $ids = fn (string $q) => collect($this->getJson('/v1/admin/orders?page=1&per_page=25&search='.urlencode($q))
        ->assertOk()->json('data'))->pluck('orderSales_id')->all();

    expect($ids("#{$id}"))->toBe([$id])
        ->and($ids("# {$id}"))->toBe([$id])
        ->and($ids((string) $id))->toContain($id);
});

it('las opciones de órdenes traen el id que filtra la Torre', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $negocios = collect($this->getJson('/v1/admin/orders-opciones')->assertOk()->json('negocios'));
    $fila = $negocios->firstWhere('name', $e->negocio->name);

    expect($fila)->toHaveKey('id')->and((int) $fila['id'])->toBe((int) $e->negocio->id);
});
