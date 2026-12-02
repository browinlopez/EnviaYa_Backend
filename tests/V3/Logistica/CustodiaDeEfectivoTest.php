<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function saldoDeLaVista(int $domiciliario): float
{
    return (float) DB::table('v_courier_cash_balances')->where('courier_id', $domiciliario)->value('balance');
}

it('ADR-007 §3: el cobro sube el saldo de la vista y la consignación solo lo baja al confirmarse', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e, unidades: 3);
    Flota::entregar($e, $id, $e->domi);
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    expect(saldoDeLaVista($domi))->toBe($total);

    Flota::como($e->domi);
    $this->getJson('/v1/domiciliaries/cash-balance')->assertOk()
        ->assertJsonPath('balance', $total == (int) $total ? (int) $total : $total)
        ->assertJsonPath('movements.0.type', 'recaudo')
        ->assertJsonPath('movements.0.order_id', $id);

    $deposito = $this->postJson('/v1/domiciliaries/deposits', ['amount' => 5000, 'reference' => 'BANCO-123'])
        ->assertCreated()->assertJsonPath('deposit.state', 'pendiente')->assertJsonPath('deposit.canal', 'consignacion')
        ->json('deposit.id');
    expect(saldoDeLaVista($domi))->toBe($total);

    // El equipo la confirma contra el extracto: ahí baja, con su apunte negativo atado al depósito.
    Flota::como(Personas::con(4));
    $this->getJson('/v1/admin/cash-deposits?state=pendiente')->assertOk()->assertJsonPath('data.0.id', $deposito);
    $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada', 'notes' => 'Extracto del día'])
        ->assertOk()->assertJsonPath('deposit.state', 'confirmada');
    $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada'])->assertStatus(422);

    expect(saldoDeLaVista($domi))->toBe($total - 5000)
        ->and(DB::table('cash_movements')->where('deposit_id', $deposito)->first(['type', 'amount']))
        ->toEqual((object) ['type' => 'deposit', 'amount' => '-5000.00']);
    $this->getJson('/v1/admin/cash-balances')->assertOk()->assertJsonPath('data.0.domiciliary_id', $domi);

    // Una rechazada no toca el saldo.
    Flota::como($e->domi);
    $otra = $this->postJson('/v1/domiciliaries/deposits', ['amount' => 1000])->json('deposit.id');
    Flota::como(Personas::con(4));
    $this->putJson("/v1/admin/cash-deposits/{$otra}", ['state' => 'rechazada'])->assertOk();
    expect(saldoDeLaVista($domi))->toBe($total - 5000);
});

it('la tienda recibe en el mostrador lo que el domiciliario cobró de sus pedidos, sin contar dos veces el reintento', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e, unidades: 2);
    Flota::entregar($e, $id, $e->domi);
    $total = (int) DB::table('sales')->where('id', $id)->value('total');

    Flota::como($e->dueno);
    $this->getJson('/v1/negocio/efectivo')->assertOk()
        ->assertJsonPath('domiciliarios.0.pendiente', $total)->assertJsonPath('resumen.pendiente', $total);

    // No puede recibir más de lo que cobró para esta tienda.
    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => $total + 1])->assertStatus(422);

    $clave = (string) Str::uuid();
    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => 2000, 'idempotency_key' => $clave])->assertCreated();
    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => 2000, 'idempotency_key' => $clave])->assertCreated();

    $deposito = DB::table('cash_deposits')->where('courier_id', $domi)->first();
    expect(DB::table('cash_deposits')->where('courier_id', $domi)->count())->toBe(1)
        ->and($deposito->channel)->toBe('store_counter')
        ->and($deposito->business_id)->toBe($e->negocio->id)
        ->and($deposito->status)->toBe('confirmed')
        ->and(saldoDeLaVista($domi))->toBe((float) $total - 2000);

    $this->getJson('/v1/negocio/efectivo')->assertOk()
        ->assertJsonPath('domiciliarios.0.pendiente', $total - 2000)
        ->assertJsonPath('entregas.0.monto', 2000)
        ->assertJsonPath('resumen.entregas_hoy', 1);
});
