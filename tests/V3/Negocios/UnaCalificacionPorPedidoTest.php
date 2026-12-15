<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// El pedido calificado seguía con «Calificar» y aceptaba otra: la reseña ya sabe su pedido.
beforeEach(fn () => Queue::fake());

function calificar(Pedidos $e, int $pedido, string $tipo, int $id, int $estrellas = 5): TestResponse
{
    Sanctum::actingAs($e->vecino);

    return test()->postJson('/v1/reviews/store', [
        'user_id' => $e->vecino->getKey(), 'type' => $tipo, 'id' => $id,
        'qualification' => $estrellas, 'order_id' => $pedido,
    ]);
}

function yaCalificado(Pedidos $e, int $pedido): mixed
{
    Sanctum::actingAs($e->vecino);

    return collect(test()->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])->assertOk()->json('orders'))
        ->firstWhere('order_id', $pedido)['has_review'] ?? null;
}

it('calificar el pedido lo marca calificado y una segunda vez responde 409, a la tienda y al domiciliario', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $tienda = (int) $e->negocio->getKey();
    $domi = Flota::domiId($e->domi);

    expect(yaCalificado($e, $id))->toBe(0);

    calificar($e, $id, 'business', $tienda)->assertCreated()->assertJsonMissingPath('review.sale_id');
    expect(yaCalificado($e, $id))->toBe(1);
    calificar($e, $id, 'domiciliary', $domi)->assertCreated();

    calificar($e, $id, 'business', $tienda, 1)->assertStatus(409)->assertJsonPath('reason', 'ya_calificado');
    calificar($e, $id, 'domiciliary', $domi, 1)->assertStatus(409);

    expect(DB::table('business_reviews')->where('sale_id', $id)->count())->toBe(1)
        ->and(DB::table('courier_reviews')->where('sale_id', $id)->count())->toBe(1)
        ->and($e->negocio->fresh()->qualification)->toBe('5.00');
});

it('un pedido ajeno o de otra tienda no se ata a la reseña ni la bloquea', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $otra = Pedidos::armar();

    calificar($e, $id, 'business', (int) $otra->negocio->getKey())->assertCreated();
    calificar($e, $id, 'business', (int) $otra->negocio->getKey())->assertCreated();

    $ajeno = Flota::despachado($otra);
    calificar($e, $ajeno, 'business', (int) $otra->negocio->getKey())->assertCreated();

    expect(DB::table('business_reviews')->whereIn('sale_id', [$id, $ajeno])->count())->toBe(0)
        ->and(yaCalificado($e, $id))->toBe(0);
});
