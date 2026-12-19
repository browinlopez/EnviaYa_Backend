<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

function buyerIdDe(int $userId): int
{
    return (int) DB::table('buyers')->where('user_id', $userId)->value('id');
}

function ultimoDomicilio(int $buyerId): float
{
    return (float) DB::table('sales')->where('buyer_id', $buyerId)->orderByDesc('id')->value('delivery_fee');
}

function saldoDomicilios(int $userId): int
{
    return (int) DB::table('delivery_credits')
        ->where('user_id', $userId)
        ->where('status', 1)
        ->whereNull('used_sale_id')
        ->count();
}

it('apagado, el primer pedido paga su domicilio y no otorga créditos', function () {
    $p = Pedidos::armar();

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    expect(ultimoDomicilio(buyerIdDe($p->vecino->getKey())))->toBeGreaterThan(0.0)
        ->and(saldoDomicilios($p->vecino->getKey()))->toBe(0);
});

it('encendido, la primera compra lleva el domicilio gratis y abona 3 créditos', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);

    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    expect(ultimoDomicilio(buyerIdDe($p->vecino->getKey())))->toBe(0.0)
        ->and(saldoDomicilios($p->vecino->getKey()))->toBe(3);
});

it('encendido, el segundo pedido gasta un crédito y queda gratis', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);

    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();
    expect(saldoDomicilios($p->vecino->getKey()))->toBe(3);

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated();

    expect(ultimoDomicilio(buyerIdDe($p->vecino->getKey())))->toBe(0.0)
        ->and(saldoDomicilios($p->vecino->getKey()))->toBe(2);
});

it('apagado, la primera compra no lleva descuento de bienvenida', function () {
    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    $buyerId = buyerIdDe($p->vecino->getKey());
    $discount = (float) DB::table('sales')->where('buyer_id', $buyerId)->orderByDesc('id')->value('discount');

    expect($discount)->toBe(0.0)
        ->and(DB::table('sale_discounts')->where('type', 'welcome')->exists())->toBeFalse();
});

it('encendido, la primera compra descuenta el 20% como welcome de plataforma', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);

    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 2)])->assertCreated();

    $buyerId = buyerIdDe($p->vecino->getKey());
    $venta = DB::table('sales')->where('buyer_id', $buyerId)->orderByDesc('id')
        ->first(['id', 'subtotal', 'discount']);
    $esperado = min(4000.0, round((float) $venta->subtotal * 0.20, 2));

    $fila = DB::table('sale_discounts')->where('sale_id', $venta->id)->where('type', 'welcome')
        ->first(['amount', 'funding_source']);

    expect((float) $venta->discount)->toEqual($esperado)
        ->and($fila)->not->toBeNull()
        ->and((float) $fila->amount)->toEqual($esperado)
        ->and($fila->funding_source)->toBe('platform');
});

function cancelarComoVecino(Pedidos $p, int $id): void
{
    Sanctum::actingAs($p->vecino);
    test()->putJson("/v1/orders/{$id}/cancel", ['motivo' => 'Me equivoqué'])->assertOk();
}

it('cancelar la primera compra anula los 3 créditos y la siguiente vuelve a ser la primera', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);

    $p = Pedidos::armar();
    $id = (int) $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    expect(saldoDomicilios($p->vecino->getKey()))->toBe(3);

    cancelarComoVecino($p, $id);
    expect(saldoDomicilios($p->vecino->getKey()))->toBe(0);

    $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated();
    $venta = DB::table('sales')->where('buyer_id', buyerIdDe($p->vecino->getKey()))->orderByDesc('id')->first(['discount', 'delivery_fee']);

    expect((float) $venta->discount)->toBe(700.0)
        ->and((float) $venta->delivery_fee)->toBe(0.0)
        ->and(saldoDomicilios($p->vecino->getKey()))->toBe(3);
});

it('cancelar un pedido pagado con un crédito lo devuelve a la billetera', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);

    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated();
    $id = (int) $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    expect(saldoDomicilios($p->vecino->getKey()))->toBe(2);

    cancelarComoVecino($p, $id);

    expect(saldoDomicilios($p->vecino->getKey()))->toBe(3);
});

it('el pedido a una dirección de conjunto guarda el conjunto aunque la comisión esté apagada', function () {
    $c = Conjunto::armar();
    $p = Pedidos::armar();
    // Con torre y apartamento: la base no deja una dirección de conjunto sin su unidad.
    $p->direccion = $c->direccion($p->vecino, '1', '101');
    $p->direccion->update(['latitude' => $p->negocio->latitude, 'longitude' => $p->negocio->longitude]);

    $id = (int) $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    $venta = DB::table('sales')->where('id', $id)->first(['complex_id', 'complex_fee']);
    expect((int) $venta->complex_id)->toBe((int) $c->id)
        ->and((float) $venta->complex_fee)->toBe(0.0);
});

it('si el QR de la primera compra falla, la bienvenida sigue y los créditos no se duplican', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);
    Bold::falso();
    Bold::$cerrada = true;

    $p = Pedidos::armar();
    $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)], ['methods_id' => 5])->assertStatus(422);
    expect(saldoDomicilios($p->vecino->getKey()))->toBe(0);

    Bold::$cerrada = false;
    $id = (int) $p->pedir([Pedidos::unidades($p->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $id)->value('discount'))->toBe(700.0)
        ->and(saldoDomicilios($p->vecino->getKey()))->toBe(3);
});
