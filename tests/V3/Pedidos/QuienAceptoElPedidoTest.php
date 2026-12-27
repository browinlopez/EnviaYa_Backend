<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// La historia del pedido dice quién lo aceptó: la tienda o la central que aceptó por ella.

function pasoDeAceptado(int $pedido): ?array
{
    $historial = test()->getJson("/v1/admin/orders/{$pedido}")->assertOk()->json('historial') ?? [];

    return collect($historial)->firstWhere('que', 'La tienda lo aceptó');
}

it('cuando acepta la tienda queda su nombre', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    expect((int) DB::table('sales')->where('id', $id)->value('accepted_by'))->toBe((int) $e->dueno->getKey());

    Sanctum::actingAs(Personas::con(4));
    expect(pasoDeAceptado($id)['por'] ?? null)->toBe($e->dueno->name);
});

it('cuando acepta la central queda quien de la central', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    $central = Personas::con(4);
    Sanctum::actingAs($central);
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 2])->assertOk()->assertJsonPath('order.state', 2);

    expect((int) DB::table('sales')->where('id', $id)->value('accepted_by'))->toBe((int) $central->getKey())
        ->and(pasoDeAceptado($id)['por'] ?? null)->toBe($central->name);
});
