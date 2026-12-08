<?php

declare(strict_types=1);

use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function domiConSaldo(): Pedidos
{
    $e = Pedidos::armar();
    $id = Flota::despachado($e, unidades: 3);
    Flota::entregar($e, $id, $e->domi);

    return $e;
}

function saldoDe(Pedidos $e): float
{
    return (float) DB::table('v_courier_cash_balances')->where('courier_id', Flota::domiId($e->domi))->value('balance');
}

it('el saldo sale de la sesión: pedir el de otro por parámetro devuelve el propio', function () {
    $e = domiConSaldo();
    $otro = Flota::otroDomi($e->negocio);

    Flota::como($otro);
    $this->getJson('/v1/domiciliaries/cash-balance?domiciliary_id='.Flota::domiId($e->domi))->assertOk()
        ->assertJsonPath('balance', 0)->assertJsonCount(0, 'movements');
});

it('quien no es domiciliario no tiene saldo que ver ni consignación que declarar', function () {
    Flota::como(Personas::con(1));

    $this->getJson('/v1/domiciliaries/cash-balance')->assertStatus(403);
    $this->postJson('/v1/domiciliaries/deposits', ['amount' => 1000])->assertStatus(403);
});

it('no se declara una consignación sin monto o con monto en cero', function () {
    $e = domiConSaldo();
    Flota::como($e->domi);

    $this->postJson('/v1/domiciliaries/deposits', [])->assertStatus(422)->assertJsonValidationErrors('amount');
    $this->postJson('/v1/domiciliaries/deposits', ['amount' => 0])->assertStatus(422)->assertJsonValidationErrors('amount');
    expect(DB::table('cash_deposits')->where('courier_id', Flota::domiId($e->domi))->count())->toBe(0);
});

it('el domiciliario no confirma su propia consignación, ni aunque también sea del equipo', function () {
    $e = domiConSaldo();
    $antes = saldoDe($e);
    Flota::como($e->domi);
    $deposito = $this->postJson('/v1/domiciliaries/deposits', ['amount' => $antes])->assertCreated()->json('deposit.id');

    $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada'])->assertStatus(403);

    Personas::darRol($e->domi, RolesDelUsuario::ADMIN);
    Flota::como($e->domi->fresh());
    $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada'])->assertStatus(403);

    expect(saldoDe($e))->toBe($antes)
        ->and(DB::table('cash_deposits')->where('id', $deposito)->value('status'))->toBe('pending');
});

it('la nota de quien confirma queda guardada con su autor', function () {
    $e = domiConSaldo();
    Flota::como($e->domi);
    $deposito = $this->postJson('/v1/domiciliaries/deposits', ['amount' => 1000, 'reference' => '4482910'])->json('deposit.id');
    $contable = Personas::con(4);

    Flota::como($contable);
    $this->putJson("/v1/admin/cash-deposits/{$deposito}", ['state' => 'confirmada', 'notes' => 'Extracto del 5'])->assertOk();

    expect(DB::table('cash_deposits')->where('id', $deposito)->first(['notes', 'confirmed_by']))
        ->toEqual((object) ['notes' => 'Extracto del 5', 'confirmed_by' => $contable->getKey()]);
});
