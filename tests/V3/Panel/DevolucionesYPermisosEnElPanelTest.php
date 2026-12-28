<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// El panel ve lo que las tiendas devuelven y lo que le quedan debiendo al cliente en saldo a favor.
function devolucionesParaElPanel(): Pedidos
{
    $e = Pedidos::armar();
    $venta = Devoluciones::delMostrador($e, 3);
    $pedido = Devoluciones::pedidoEntregado($e, 3);
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1, 'al_estante' => 0]], 'motivo' => 'danado',
    ])->assertCreated();

    return $e;
}

it('Pagos lista las devoluciones de las tiendas con su resumen y filtros', function () {
    $e = devolucionesParaElPanel();
    $destinoDelPedido = DB::table('returns')->where('business_id', $e->negocio->id)->where('reason', 'danado')->value('destination');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/payments/devoluciones?page=1&business_id={$e->negocio->id}")->assertOk();

    expect($r->json('meta.total'))->toBe(2)
        ->and($r->json('summary.devoluciones'))->toBe(2)
        ->and((float) $r->json('summary.devuelto'))->toBe(7000.0)
        ->and(collect($r->json('data'))->pluck('reason')->sort()->values()->all())->toBe(['danado', 'no_lo_quiere'])
        ->and($r->json('data.0.business_name'))->toBe($e->negocio->name);

    $this->getJson("/v1/admin/payments/devoluciones?page=1&business_id={$e->negocio->id}&destino={$destinoDelPedido}")
        ->assertOk()->assertJsonPath('data.0.destination', $destinoDelPedido);
    $this->getJson('/v1/admin/payments/devoluciones?page=1&desde=2020-01-01&hasta=2020-01-31')
        ->assertOk()->assertJsonPath('meta.total', 0);
});

it('Pagos lista el saldo a favor que les quedó a los clientes', function () {
    $e = devolucionesParaElPanel();
    $saldo = (float) DB::table('v_customer_balances')->where('business_id', $e->negocio->id)->sum('balance');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson("/v1/admin/payments/saldos-a-favor?page=1&business_id={$e->negocio->id}")->assertOk();

    expect($saldo)->toBeGreaterThan(0.0)
        ->and((float) $r->json('summary.total'))->toBe($saldo)
        ->and($r->json('summary.clientes'))->toBe(1)
        ->and($r->json('data.0.customer_name'))->toBe($e->vecino->name)
        ->and($r->json('data.0.last_movement_at'))->not->toBeNull();
});

it('quien no ve Pagos no ve devoluciones ni saldos', function () {
    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/admin/payments/devoluciones')->assertForbidden();
    $this->getJson('/v1/admin/payments/saldos-a-favor')->assertForbidden();
});

it('la ficha de la tienda muestra qué le dejó el dueño a cada administrador', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $id = $this->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Panel', 'email' => 'panel-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    $this->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => ['pedidos', 'chats']])->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $equipo = collect($this->getJson("/v1/admin/tiendas/{$e->negocio->id}/modulos")->assertOk()->json('equipo'));

    expect($equipo->firstWhere('rol', 'dueno')['permisos'])->toBeNull()
        ->and($equipo->firstWhere('user_id', $id)['permisos'])->toBe(['pedidos', 'chats']);
});
