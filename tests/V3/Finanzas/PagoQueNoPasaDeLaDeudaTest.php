<?php

declare(strict_types=1);

use App\Models\Operacion\CashDeposit;
use App\Services\CustodiaDeEfectivo;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un pago mayor que la deuda dejaba «A favor suyo» al domiciliario: se frena en el servidor.

/** @return array{0: Pedidos, 1: int, 2: float} el escenario, el domiciliario y lo que debe */
function domiciliarioQueDebe(): array
{
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e, unidades: 3);
    Flota::entregar($e, $id, $e->domi);

    return [$e, $domi, app(CustodiaDeEfectivo::class)->saldo($domi)];
}

it('el panel no registra un pago más grande que lo que el domiciliario debe', function () {
    [$e, $domi, $debe] = domiciliarioQueDebe();
    Flota::como(Personas::con(4));

    $this->postJson('/v1/admin/cash-deposits', ['domiciliary_id' => $domi, 'amount' => $debe + 500000])
        ->assertStatus(422)
        ->assertJsonPath('message', $e->domi->name.' solo debe $'.number_format($debe, 0, ',', '.').'. No puedes registrar más de eso.');
    expect(app(CustodiaDeEfectivo::class)->saldo($domi))->toBe($debe)
        ->and(DB::table('cash_deposits')->where('courier_id', $domi)->count())->toBe(0);

    // Lo justo sí pasa y lo deja en cero; después ya no debe nada.
    $this->postJson('/v1/admin/cash-deposits', ['domiciliary_id' => $domi, 'amount' => $debe])->assertCreated();
    expect(app(CustodiaDeEfectivo::class)->saldo($domi))->toBe(0.0);
    $this->postJson('/v1/admin/cash-deposits', ['domiciliary_id' => $domi, 'amount' => 1000])
        ->assertStatus(422)->assertJsonPath('message', $e->domi->name.' no debe nada ahora. No puedes registrar un pago.');
});

it('confirmar una consignación más grande que la deuda se rechaza y la deja pendiente', function () {
    [$e, $domi, $debe] = domiciliarioQueDebe();
    Flota::como($e->domi);
    $grande = $this->postJson('/v1/domiciliaries/deposits', ['amount' => $debe + 1000])->assertCreated()->json('deposit.id');
    $justa = $this->postJson('/v1/domiciliaries/deposits', ['amount' => $debe])->assertCreated()->json('deposit.id');

    Flota::como(Personas::con(4));
    $this->putJson("/v1/admin/cash-deposits/{$grande}", ['state' => 'confirmada'])->assertStatus(422);
    expect(DB::table('cash_deposits')->where('id', $grande)->value('status'))->toBe(CashDeposit::PENDIENTE);

    $this->putJson("/v1/admin/cash-deposits/{$justa}", ['state' => 'confirmada'])->assertOk();
    expect(app(CustodiaDeEfectivo::class)->saldo($domi))->toBe(0.0);
});
