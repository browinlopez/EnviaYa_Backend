<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\CancelacionDelPedido;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El borrador que espera a Bold no existe para nadie, y cancelar decide con la fila ya bloqueada.
beforeEach(fn () => Bold::falso());

function borradorSinPagar(Pedidos $e): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
}

it('la tienda no puede aceptar, cancelar, marcar listo ni ver el PIN de un borrador sin pagar', function () {
    $e = Pedidos::armar();
    $id = borradorSinPagar($e);

    $e->mover($e->dueno, $id, 2)->assertNotFound();
    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'No tengo arroz'])->assertNotFound();
    $this->postJson("/v1/negocio/pedidos/{$id}/listo")->assertNotFound();
    $this->getJson("/v1/negocio/pedidos/{$id}/pin")->assertNotFound();

    expect(DB::table('sales')->where('id', $id)->first(['status', 'accepted_at']))
        ->toEqual((object) ['status' => 'draft', 'accepted_at' => null]);
});

it('el vecino tampoco cancela un borrador: no sale en su historial', function () {
    $e = Pedidos::armar();
    $id = borradorSinPagar($e);

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$id}/cancel")->assertNotFound();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('draft');
});

it('cancelar vuelve a mirar el estado con la fila bloqueada', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    // Lo que leyó la petición del vecino antes de que la tienda aceptara.
    $leido = OrdersSales::findOrFail($id);
    $e->mover($e->dueno, $id, 2)->assertOk();

    $hecho = app(CancelacionDelPedido::class)->cancelar($leido, $e->vecino->getKey(), CancelacionDelPedido::COMPRADOR, null, [OrdersSales::NUEVO]);

    expect($hecho['cambio'])->toBeTrue()
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('confirmed');
});
