<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// El incidente se cuelga de su pedido; editar al domiciliario sin tiendas no lo desvincula.

it('un incidente se vincula al pedido en que ocurrió y lo devuelve en la lista', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4));
    $incidente = $this->postJson('/v1/admin/sst/incidentes', [
        'occurred_at' => now()->toIso8601String(), 'type' => 'caida', 'description' => 'Se cayó entregando',
        'order_id' => $id,
    ])->assertCreated()->json('id');

    expect((int) DB::table('safety_incidents')->where('id', $incidente)->value('sale_id'))->toBe($id);
    $fila = collect($this->getJson('/v1/admin/sst/incidentes')->assertOk()->json('data'))->firstWhere('id', $incidente);
    expect((int) $fila['order_id'])->toBe($id);
});

it('rechaza un pedido que no existe y deja quitar el vínculo', function () {
    Sanctum::actingAs(Personas::con(4));
    $this->postJson('/v1/admin/sst/incidentes', [
        'occurred_at' => now()->toIso8601String(), 'type' => 'caida', 'description' => 'x', 'order_id' => 99999999,
    ])->assertStatus(422)->assertJsonValidationErrors('order_id');

    $e = Pedidos::armar();
    $id = Flota::aceptado($e);
    Sanctum::actingAs(Personas::con(4));
    $incidente = $this->postJson('/v1/admin/sst/incidentes', [
        'occurred_at' => now()->toIso8601String(), 'type' => 'caida', 'description' => 'x', 'order_id' => $id,
    ])->assertCreated()->json('id');
    $this->putJson("/v1/admin/sst/incidentes/{$incidente}", ['order_id' => null])->assertOk();
    expect(DB::table('safety_incidents')->where('id', $incidente)->value('sale_id'))->toBeNull();
});

it('editar el domiciliario sin mandar sus tiendas no lo desvincula', function () {
    $e = Pedidos::armar();
    $courier = Flota::domiId($e->domi);
    $antes = DB::table('business_couriers')->where('courier_id', $courier)->where('status', 1)->count();
    expect($antes)->toBeGreaterThan(0);

    Sanctum::actingAs(Personas::con(4));
    $this->putJson("/v1/admin/domiciliaries/{$courier}", ['name' => 'Nombre corregido', 'phone' => '3001112233'])->assertOk();

    expect(DB::table('business_couriers')->where('courier_id', $courier)->where('status', 1)->count())->toBe($antes);
});
