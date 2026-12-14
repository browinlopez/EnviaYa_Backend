<?php

declare(strict_types=1);

use App\Models\Order\AsignacionDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

/**
 * LA CENTRAL INTERVIENE EL PEDIDO.
 *
 * El flujo normal deja mover el estado solo al negocio y al domiciliario. Estos
 * endpoints le dan al panel la palanca que faltaba —reasignar y mover estado—
 * saltando la regla de PROPIEDAD pero no las de INTEGRIDAD. Es lo que resuelve
 * la contradicción vieja: al bloquear a un repartidor quedaban pedidos huérfanos
 * que el sistema avisaba y nadie podía recolocar.
 */

// Un domiciliario disponible y NO vinculado a la tienda.
function domiSuelto(): int
{
    $u = Personas::con(3);
    DB::table('couriers')->where('user_id', $u->getKey())->update(['is_available' => true]);

    return (int) DB::table('couriers')->where('user_id', $u->getKey())->value('id');
}

it('la central reasigna el domiciliario de un pedido en camino', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);                 // en camino con $e->domi
    $anterior = Flota::domiId($e->domi);
    $otro = Flota::otroDomi($e->negocio);        // otro vinculado y disponible
    $nuevo = Flota::domiId($otro);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/asignar-domiciliario", ['domiciliary_id' => $nuevo])
        ->assertOk()->assertJsonPath('order.state', 3);

    // La anterior quedó cerrada con motivo «reasignación»; la nueva, viva y del otro.
    $previa = AsignacionDeEntrega::where('sale_id', $id)->where('courier_id', $anterior)->first();
    expect($previa->ended_at)->not->toBeNull()
        ->and($previa->end_reason)->toBe('reassigned');

    $activa = AsignacionDeEntrega::where('sale_id', $id)->whereNull('ended_at')->first();
    expect((int) $activa->courier_id)->toBe($nuevo);

    // El pedido volvió a la tienda y salió otra vez: handoff + nueva asignación.
    expect(Flota::eventos($id))->toContain('returned_to_store')->toContain('assigned');
    expect(DB::table('sale_fulfillments')->where('sale_id', $id)->value('status'))->toBe('dispatched');
});

it('no reasigna a un domiciliario que no está vinculado al negocio', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/asignar-domiciliario", ['domiciliary_id' => domiSuelto()])
        ->assertStatus(422)->assertJsonPath('reason', 'no_vinculado');

    // No tocó la asignación que ya tenía.
    expect(AsignacionDeEntrega::where('sale_id', $id)->whereNull('ended_at')->count())->toBe(1);
});

it('recoloca un pedido huérfano: su domiciliario fue bloqueado y la central le pone otro', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);

    // Al bloquear al repartidor su asignación se cierra, pero el pedido sigue en camino.
    DB::table('delivery_assignments')->where('sale_id', $id)->whereNull('ended_at')
        ->update(['ended_at' => now(), 'end_reason' => 'courier_blocked']);
    expect(AsignacionDeEntrega::where('sale_id', $id)->whereNull('ended_at')->count())->toBe(0);

    $otro = Flota::otroDomi($e->negocio);
    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/asignar-domiciliario", ['domiciliary_id' => Flota::domiId($otro)])
        ->assertOk()->assertJsonPath('order.state', 3);

    $activa = AsignacionDeEntrega::where('sale_id', $id)->whereNull('ended_at')->first();
    expect((int) $activa->courier_id)->toBe(Flota::domiId($otro));
});

it('la central acepta un pedido nuevo que la tienda no atendió', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 2])
        ->assertOk()->assertJsonPath('order.state', 2);
});

it('la central cancela un pedido activo con su motivo', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 5, 'motivo' => 'Negocio cerrado por hoy'])
        ->assertOk()->assertJsonPath('order.state', 5);

    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled');
});

it('rechaza una transición ilegal: un pedido entregado no vuelve a preparación', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);          // entregado (4)

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/orders/{$id}/mover-estado", ['state' => 2])
        ->assertStatus(422);
});
