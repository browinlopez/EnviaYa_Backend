<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Entre despachar y entregar: aviso «para tomar», PIN, «Llegué», vuelto, soltar y novedad.
beforeEach(fn () => Queue::fake());

function avisosEnLaCalle(int $usuario, string $tipo): int
{
    return DB::table('notifications')->where('user_id', $usuario)->where('type', $tipo)->count();
}

function pinMalo(int $pedido): string
{
    return str_pad((string) (((int) PinDeEntrega::de($pedido) + 1) % 1000), 3, '0', STR_PAD_LEFT);
}

it('al aceptar, el aviso llega a los domiciliarios disponibles del negocio y no a los demás', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $apagado = Flota::otroDomi($e->negocio);
    DB::table('couriers')->where('user_id', $apagado->getKey())->update(['is_available' => false]);
    $ajeno = Personas::con(3);
    DB::table('couriers')->where('user_id', $ajeno->getKey())->update(['is_available' => true]);

    $id = Flota::aceptado($e);

    expect(avisosEnLaCalle($e->domi->getKey(), 'pedido_para_tomar'))->toBe(1)
        ->and(avisosEnLaCalle($otro->getKey(), 'pedido_para_tomar'))->toBe(1)
        ->and(avisosEnLaCalle($apagado->getKey(), 'pedido_para_tomar'))->toBe(0)
        ->and(avisosEnLaCalle($ajeno->getKey(), 'pedido_para_tomar'))->toBe(0)
        ->and(json_decode((string) DB::table('notifications')->where('user_id', $e->domi->getKey())
            ->where('type', 'pedido_para_tomar')->value('data'), true)['order_id'])->toBe($id);
});

it('despachar crea un PIN de 3 dígitos que no viaja en el JSON del pedido', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    $r = $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();

    expect(OrdersSales::findOrFail($id)->pin_entrega)->toMatch('/^\d{3}$/')
        ->and(OrdersSales::findOrFail($id)->toArray())->not->toHaveKey('pin_entrega')
        ->and($r->getContent())->not->toContain('pin_entrega')->not->toContain('delivery_pin_hash')
        ->and($r->json('order'))->not->toHaveKey('pin');
});

it('el comprador y el negocio ven el PIN; el domiciliario no puede pedirlo', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Sanctum::actingAs($e->vecino);
    $this->getJson("/v1/orders/{$id}/pin")->assertOk()->assertJsonPath('data.pin', PinDeEntrega::de($id));
    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/pin")->assertOk()->assertJsonPath('data.pin', PinDeEntrega::de($id));
    Sanctum::actingAs($e->domi);
    $this->getJson("/v1/orders/{$id}/pin")->assertNotFound();
});

it('el domiciliario no entrega sin PIN, y el equivocado le dice cuántos intentos quedan', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    $e->mover($e->domi, $id, 4)->assertStatus(422)->assertJsonPath('reason', 'pin_requerido');
    $e->mover($e->domi, $id, 4, ['pin' => pinMalo($id)])->assertStatus(422)->assertJsonPath('intentos_restantes', 4);

    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::EN_CAMINO);
    Flota::entregar($e, $id, $e->domi);
});

it('a los cinco fallos el PIN se bloquea, aunque luego acierte', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    foreach (range(1, 5) as $_) {
        $e->mover($e->domi, $id, 4, ['pin' => pinMalo($id)])->assertStatus(422);
    }

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');
    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::EN_CAMINO);
});

it('guarda con qué pagó y el vuelto lo calcula el servidor', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    $total = (float) OrdersSales::findOrFail($id)->total;

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id), 'paga_con' => $total + 2500])->assertOk();

    $p = OrdersSales::findOrFail($id);
    expect((float) $p->cash_received)->toBe($total + 2500)->and((float) $p->change_given)->toBe(2500.0);
});

it('un billete que no alcanza se rechaza y no entrega', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id), 'paga_con' => 1000])
        ->assertStatus(422)->assertJsonPath('reason', 'paga_con_insuficiente');
    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::EN_CAMINO);
});

it('«Llegué» avisa al comprador una sola vez; sobre un pedido ajeno es 404', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    expect(avisosEnLaCalle($e->vecino->getKey(), 'domiciliario_llego'))->toBe(1)
        ->and(OrdersSales::findOrFail($id)->llego_at)->not->toBeNull();

    Flota::como($otro);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertNotFound();
});

it('soltar avisa al negocio y a los demás domiciliarios, no a quien lo soltó', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e);
    DB::table('notifications')->where('type', 'pedido_para_tomar')->delete();

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'moto'])->assertOk();

    expect(avisosEnLaCalle($e->dueno->getKey(), 'pedido_soltado'))->toBe(1)
        ->and(avisosEnLaCalle($otro->getKey(), 'pedido_para_tomar'))->toBe(1)
        ->and(avisosEnLaCalle($e->domi->getKey(), 'pedido_para_tomar'))->toBe(0);
});

it('soltar con «otro» exige contar qué pasó, y un motivo inventado se rechaza', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::como($e->domi);

    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'otro'])
        ->assertStatus(422)->assertJsonPath('message', 'Cuéntanos qué pasó.');
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'pereza'])
        ->assertUnprocessable()->assertJsonValidationErrors('motivo');
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'pereza'])
        ->assertUnprocessable()->assertJsonValidationErrors('motivo');

    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::EN_CAMINO);
});

it('una novedad avisa al negocio y al comprador, y ese pedido ya no se entrega', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::como($e->domi);

    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertCreated();

    expect(avisosEnLaCalle($e->dueno->getKey(), 'pedido_devolviendo'))->toBe(1)
        ->and(avisosEnLaCalle($e->vecino->getKey(), 'pedido_no_entregado'))->toBe(1);
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertStatus(400);
    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::DEVOLVIENDO);
});

it('otro negocio no puede recibir la devolución, y dos veces no se recibe', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertCreated();

    Flota::como(Pedidos::armar()->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertNotFound();
    expect(OrdersSales::findOrFail($id)->state)->toBe(OrdersSales::DEVOLVIENDO);

    Flota::como($e->dueno);
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertOk();
    $this->postJson("/v1/negocio/pedidos/{$id}/devolucion")->assertStatus(422);
});

it('las listas de motivos salen del servidor', function () {
    Flota::como(Personas::con(3));

    $r = $this->getJson('/v1/domiciliaries/motivos')->assertOk()->assertJsonPath('data.con_nota.0', 'otro');

    expect(collect($r->json('data.novedad'))->pluck('clave')->all())->toContain('accidente', 'no_contesta')
        ->and(collect($r->json('data.soltar'))->pluck('clave')->all())->toContain('moto', 'otro');
});

it('un pedido migrado en camino sin PIN se entrega sin PIN', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    DB::table('sale_fulfillments')->where('sale_id', $id)->update(['delivery_pin_hash' => null]);

    $e->mover($e->domi, $id, 4)->assertOk()->assertJsonPath('order.state', OrdersSales::ENTREGADO);
});
