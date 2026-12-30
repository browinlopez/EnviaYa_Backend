<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function delTablero(Pedidos $e, int $id): array
{
    Sanctum::actingAs($e->dueno);

    return collect(test()->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()->json('orders'))
        ->firstWhere('order_id', $id);
}

it('el pedido soltado dice en el tablero quién lo soltó y por qué', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'otro', 'nota' => 'Se pinchó la llanta'])->assertOk();

    expect(delTablero($e, $id)['novedad'])->toMatchArray([
        'tipo' => 'soltado',
        'quien' => $e->domi->name,
        'motivo' => 'Otra cosa',
        'nota' => 'Se pinchó la llanta',
    ]);
});

it('el pedido que vuelve dice quién lo trae y el motivo; uno normal no trae novedad', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $normal = Flota::despachado($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertCreated();

    expect(delTablero($e, $id)['novedad'])->toMatchArray([
        'tipo' => 'devolviendo',
        'quien' => $e->domi->name,
        'motivo' => 'El cliente no contesta',
    ])->and(delTablero($e, $normal)['novedad'])->toBeNull();
});
