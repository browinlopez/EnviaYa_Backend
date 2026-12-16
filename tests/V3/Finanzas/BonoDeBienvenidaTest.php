<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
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
