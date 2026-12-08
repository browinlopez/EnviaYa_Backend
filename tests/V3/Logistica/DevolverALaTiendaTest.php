<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('ADR-007 §1: el domiciliario devuelve el pedido despachado, otro lo toma y el historial guarda las dos asignaciones', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e, unidades: 2);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'moto'])->assertOk();

    $primera = DB::table('delivery_assignments')->where('sale_id', $id)->first();
    expect(OrdersSales::find($id)->state)->toBe(OrdersSales::PREPARANDO)
        ->and(Pedidos::enLaV3($id))->toEqual((object) ['status' => 'confirmed', 'fulfillment' => 'ready'])
        ->and($primera->ended_at)->not->toBeNull()
        ->and($primera->end_reason)->toBe('returned_to_store')
        ->and(Flota::eventos($id))->toBe(['assigned', 'picked_up', 'returned_to_store'])
        ->and(DB::table('delivery_events')->where('event_type', 'returned_to_store')->value('notes'))
        ->toBe('Soltado: Problema con la moto')
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->first(['dispatched_at', 'delivery_pin_hash']))
        ->toEqual((object) ['dispatched_at' => null, 'delivery_pin_hash' => null]);

    // Ya no es suyo: no lo ve como propio y no puede reportar novedades.
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()->assertJsonPath('resumen.en_camino', 0);
    $this->postJson("/v1/domiciliaries/orders/{$id}/novedad", ['motivo' => 'no_contesta'])->assertNotFound();

    // Vuelve a estar para tomar y otro domiciliario lo toma con una asignación nueva.
    Flota::como($otro);
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()->assertJsonPath('resumen.por_tomar', 1);
    $e->mover($otro, $id, 3, ['user_id' => $otro->getKey()])->assertOk()->assertJsonPath('order.state', 3);
    Flota::entregar($e, $id, $otro);

    $asignaciones = DB::table('delivery_assignments')->where('sale_id', $id)->orderBy('id')->get();
    expect($asignaciones)->toHaveCount(2)
        ->and($asignaciones->pluck('courier_id')->all())->toBe([Flota::domiId($e->domi), Flota::domiId($otro)])
        ->and($asignaciones[1]->end_reason)->toBeNull()
        ->and(Flota::eventos($id))->toBe([
            'assigned', 'picked_up', 'returned_to_store', 'assigned', 'accepted', 'picked_up', 'delivered',
        ])
        ->and(OrdersSales::find($id)->domiciliary_id)->toBe(Flota::domiId($otro))
        ->and(DB::table('cash_movements')->where('sale_id', $id)->value('courier_id'))->toBe(Flota::domiId($otro));
});

it('después de «Llegué» no se devuelve: lo que no se entrega en la puerta es una novedad', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Flota::como($e->domi);
    $this->postJson("/v1/domiciliaries/orders/{$id}/llegue")->assertOk();
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'lejos'])->assertStatus(422);

    expect(Pedidos::enLaV3($id)->fulfillment)->toBe('arrived')
        ->and(DB::table('delivery_assignments')->where('sale_id', $id)->whereNull('ended_at')->count())->toBe(1);
});

it('otro domiciliario no puede soltar un pedido que no lleva', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::despachado($e);

    Flota::como($otro);
    $this->postJson("/v1/domiciliaries/orders/{$id}/soltar", ['motivo' => 'lejos'])->assertNotFound();
    expect(Pedidos::enLaV3($id)->fulfillment)->toBe('dispatched');
});

it('la base no deja volver un despachado a «listo» sin cerrar su asignación devolviéndolo', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    expect(fn () => DB::transaction(fn () => DB::table('sale_fulfillments')->where('sale_id', $id)
        ->update(['status' => 'ready', 'dispatched_at' => null])))
        ->toThrow(QueryException::class, 'Only a dispatch returned to store goes back to ready');

    // Cerrar la asignación por otro motivo tampoco alcanza.
    DB::table('delivery_assignments')->where('sale_id', $id)->update(['ended_at' => now(), 'end_reason' => 'otro']);
    expect(fn () => DB::transaction(fn () => DB::table('sale_fulfillments')->where('sale_id', $id)
        ->update(['status' => 'ready', 'dispatched_at' => null])))
        ->toThrow(QueryException::class, 'Only a dispatch returned to store goes back to ready');
});
