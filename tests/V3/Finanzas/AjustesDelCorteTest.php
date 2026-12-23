<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function corteParaAjustar(string $tipo, int $id): TestResponse
{
    $hoy = now()->toDateString();

    return test()->postJson('/v1/admin/settlements', ['type' => $tipo, 'target_id' => $id, 'period_start' => $hoy, 'period_end' => $hoy]);
}

function entregarParaAjustar(Pedidos $e, int $cuantos): array
{
    $ids = [];
    for ($i = 0; $i < $cuantos; $i++) {
        $ids[] = $id = Flota::despachado($e);
        Flota::entregar($e, $id, $e->domi);
    }

    return $ids;
}

function dinero(float $valor): string
{
    return number_format($valor, 2, '.', '');
}

it('el ajuste suma al neto sin tocar las ventas, deja autor y motivo, y el corte se aprueba cuadrado', function () {
    $e = Pedidos::armar();
    $ids = entregarParaAjustar($e, 2);
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);

    $liq = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');
    $neto = (float) $this->getJson("/v1/admin/settlements/{$liq}")->json('net_payable');
    $ventasAntes = DB::table('sales')->whereIn('id', $ids)->orderBy('id')->get()->toArray();

    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 1206, 'reason' => 'Comisión cobrada al 3% en vez de 1,5%'])
        ->assertCreated()->assertJsonPath('adjustments_total', '1206.00')->assertJsonPath('net_payable', dinero($neto + 1206));
    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => -206, 'reason' => 'Devolución de un producto vencido'])
        ->assertCreated()->assertJsonPath('adjustments_total', '1000.00');

    $this->getJson("/v1/admin/settlements/{$liq}")->assertOk()
        ->assertJsonPath('net_payable', dinero($neto + 1000))->assertJsonPath('outstanding', dinero($neto + 1000))
        ->assertJsonPath('carried_in', '0.00')->assertJsonCount(2, 'adjustments')
        ->assertJsonPath('adjustments.0.amount', '1206.00')->assertJsonPath('adjustments.0.created_by_name', $admin->name)
        ->assertJsonPath('adjustments.1.reason', 'Devolución de un producto vencido');
    expect(DB::table('sales')->whereIn('id', $ids)->orderBy('id')->get()->toArray())->toEqual($ventasAntes);

    // El tope de la V3 (neto = renglones + arrastre) sigue cuadrando al aprobar.
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();

    // Aprobado ya no se ajusta ni se anula un ajuste.
    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 50, 'reason' => 'Bonificación olvidada'])
        ->assertStatus(422)->assertJsonPath('message', 'Solo se ajusta un corte en borrador. Si ya se aprobó, corrige la diferencia en el siguiente.');
    $primero = (int) DB::table('settlement_adjustments')->where('settlement_id', $liq)->min('id');
    $this->deleteJson("/v1/admin/settlements/{$liq}/adjustments/{$primero}")->assertStatus(422);
});

it('anular un ajuste lo deja en el historial y devuelve el neto; la base no deja borrarlo ni editarlo', function () {
    $e = Pedidos::armar();
    entregarParaAjustar($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');
    $neto = (float) DB::table('settlements')->where('id', $liq)->value('net_payable');
    $ajuste = (int) $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => -500, 'reason' => 'Faltante en la entrega del pedido'])
        ->assertCreated()->json('adjustment_id');

    $this->deleteJson("/v1/admin/settlements/{$liq}/adjustments/{$ajuste}")->assertOk()
        ->assertJsonPath('adjustments_total', '0.00')->assertJsonPath('net_payable', dinero($neto));
    $this->deleteJson("/v1/admin/settlements/{$liq}/adjustments/{$ajuste}")->assertStatus(422)
        ->assertJsonPath('message', 'Ese ajuste ya estaba anulado.');
    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonCount(1, 'adjustments')
        ->assertJsonPath('adjustments.0.voided_by_name', fn ($n) => is_string($n) && $n !== '');

    expect(fn () => DB::transaction(fn () => DB::table('settlement_adjustments')->where('id', $ajuste)->delete()))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('settlement_adjustments')->where('id', $ajuste)->update(['amount' => 1])))
        ->toThrow(QueryException::class);
});

it('el ajuste pide monto distinto de cero y un motivo, y no se cuela en el corte de otro', function () {
    $e = Pedidos::armar();
    entregarParaAjustar($e, 1);
    $otra = Pedidos::armar();
    entregarParaAjustar($otra, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');
    $ajena = (int) corteParaAjustar('business', $otra->negocio->id)->assertCreated()->json('id');

    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 0, 'reason' => 'Motivo suficiente'])->assertStatus(422);
    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 100, 'reason' => 'corto'])->assertStatus(422);
    $ajuste = (int) $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 100, 'reason' => 'Motivo suficiente'])->json('adjustment_id');

    $this->deleteJson("/v1/admin/settlements/{$ajena}/adjustments/{$ajuste}")->assertStatus(422)
        ->assertJsonPath('message', 'Ese ajuste no es de este corte.');
});

it('un ajuste negativo deja el corte en rojo y el siguiente lo arrastra', function () {
    $e = Pedidos::armar();
    entregarParaAjustar($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $rojo = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');
    $neto = (float) DB::table('settlements')->where('id', $rojo)->value('net_payable');
    $this->postJson("/v1/admin/settlements/{$rojo}/adjustments", ['amount' => -($neto + 300), 'reason' => 'Cobro de un faltante de inventario'])
        ->assertCreated()->assertJsonPath('net_payable', '-300.00');
    $this->putJson("/v1/admin/settlements/{$rojo}", ['state' => 1])->assertOk();

    entregarParaAjustar($e, 1);
    Sanctum::actingAs(Personas::con(4));
    $siguiente = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');
    $this->getJson("/v1/admin/settlements/{$siguiente}")->assertJsonPath('carried_from_id', $rojo)
        ->assertJsonPath('carried_in', '-300.00')->assertJsonPath('adjustments_total', '0.00');
});

it('el corte del domiciliario también se ajusta, por ejemplo con una bonificación', function () {
    $e = Pedidos::armar();
    entregarParaAjustar($e, 1);
    Sanctum::actingAs(Personas::con(4));

    $liq = (int) corteParaAjustar('domiciliary', Flota::domiId($e->domi))->assertCreated()->json('id');
    $neto = (float) DB::table('settlements')->where('id', $liq)->value('net_payable');

    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 100, 'reason' => 'Bonificación por calificación 5 estrellas'])
        ->assertCreated()->assertJsonPath('net_payable', dinero($neto + 100));
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
});

it('sin permiso de gestionar Liquidaciones no se ajusta', function () {
    $e = Pedidos::armar();
    entregarParaAjustar($e, 1);
    Sanctum::actingAs(Personas::con(4));
    $liq = (int) corteParaAjustar('business', $e->negocio->id)->assertCreated()->json('id');

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 100, 'reason' => 'Intento sin permiso'])->assertForbidden();
});
