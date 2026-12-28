<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// La tienda ve sus cortes con VeciPa'Ya, nunca los de otra, y el detalle cuadra con el neto.

function corteAprobadoDe(Pedidos $e, int $pedidos, ?float $giro = null, float $ajuste = 0): int
{
    for ($i = 0; $i < $pedidos; $i++) {
        $id = Flota::despachado($e);
        Flota::entregar($e, $id, $e->domi);
    }

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) test()->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');
    if ($ajuste !== 0.0) {
        test()->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => $ajuste, 'reason' => 'Comisión cobrada de más'])
            ->assertCreated();
    }
    test()->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
    if ($giro !== null) {
        test()->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => $giro, 'reference' => 'NQ-'.$liq, 'channel' => 'nequi'])
            ->assertCreated();
    }

    return $liq;
}

it('el dueño ve sus cortes con lo vendido, las comisiones, los ajustes, el neto y la consignación', function () {
    $e = Pedidos::armar();
    $liq = corteAprobadoDe($e, 2, 1000, 500);
    $admin = $this->getJson("/v1/admin/settlements/{$liq}")->assertOk()->json();

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $lista = $this->getJson('/v1/negocio/cortes')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $liq)
        ->assertJsonPath('data.0.estado', 'por_pagar')
        ->assertJsonPath('data.0.pedidos_count', 2)
        ->assertJsonPath('data.0.comision_bold_la_paga_veci', true)
        ->assertJsonPath('data.0.factura', null)
        ->assertJsonPath('data.0.consignaciones.0.comprobante', 'NQ-'.$liq)
        ->assertJsonPath('data.0.consignaciones.0.canal', 'nequi');
    $fila = $lista->json('data.0');

    // Las cifras son las mismas que ve el Administrador: no se calculan dos veces.
    expect($fila['vendido'])->toEqual((float) $admin['gross'])
        ->and($fila['comision_veci'])->toEqual((float) $admin['platform_fee'])
        ->and($fila['ajustes'])->toEqual(500.0)
        ->and($fila['neto'])->toEqual((float) $admin['net_payable'])
        ->and($fila['pagado'])->toEqual(1000.0)
        ->and($fila['pendiente'])->toEqual(round((float) $admin['net_payable'] - 1000, 2))
        ->and($fila['periodo'])->toBe(['desde' => $admin['period_start'], 'hasta' => $admin['period_end']]);
});

it('el detalle trae pedido por pedido y cuadra con el neto del corte', function () {
    $e = Pedidos::armar();
    $liq = corteAprobadoDe($e, 3, null, -200);

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $corte = $this->getJson("/v1/negocio/cortes/{$liq}")->assertOk()
        ->assertJsonCount(3, 'pedidos')->assertJsonCount(1, 'ajustes_detalle')
        ->assertJsonPath('ajustes_detalle.0.motivo', 'Comisión cobrada de más')->json();

    $renglones = collect($corte['pedidos'])->sum('neto');
    $cuadre = round($renglones + $corte['arrastre'] - $corte['en_mostrador'] - $corte['cobrado_en_tienda'] + $corte['ajustes'], 2);
    expect($cuadre)->toEqual($corte['neto'])
        ->and(collect($corte['pedidos'])->pluck('pedido_id')->sort()->values()->all())
        ->toBe(DB::table('settlement_items')->where('settlement_id', $liq)->orderBy('sale_id')->pluck('sale_id')->map(fn ($v) => (int) $v)->all());
});

it('una tienda nunca ve los cortes de otra, ni los borradores', function () {
    $e = Pedidos::armar();
    $ajena = Pedidos::armar();
    $deLaOtra = corteAprobadoDe($ajena, 1);
    corteAprobadoDe($e, 1);

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $ids = collect($this->getJson('/v1/negocio/cortes')->assertOk()->json('data'))->pluck('id');
    expect($ids)->not->toContain($deLaOtra)->and($ids)->toHaveCount(1);
    $this->getJson("/v1/negocio/cortes/{$deLaOtra}")->assertNotFound();

    // Un borrador todavía no es de la tienda: VeciPa'Ya lo está revisando.
    $otro = Pedidos::armar();
    $id = Flota::despachado($otro);
    Flota::entregar($otro, $id, $otro->domi);
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $borrador = (int) $this->postJson('/v1/admin/settlements', ['type' => 'business', 'target_id' => $otro->negocio->id,
        'period_start' => $hoy, 'period_end' => $hoy])->assertCreated()->json('id');
    Sanctum::actingAs(User::findOrFail($otro->dueno->id));
    $this->getJson('/v1/negocio/cortes')->assertOk()->assertJsonPath('total', 0);
    $this->getJson("/v1/negocio/cortes/{$borrador}")->assertNotFound();
});

it('el corte pagado y el que quedó en rojo se dicen como tales, y las fechas filtran', function () {
    $e = Pedidos::armar();
    $liq = corteAprobadoDe($e, 1);
    $neto = (float) DB::table('settlements')->where('id', $liq)->value('net_payable');
    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => $neto, 'reference' => 'TR-TODO', 'channel' => 'nequi'])
        ->assertCreated();

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $this->getJson('/v1/negocio/cortes')->assertJsonPath('data.0.estado', 'pagado')->assertJsonPath('data.0.pendiente', 0);
    $this->getJson('/v1/negocio/cortes?desde='.now()->addDay()->toDateString())->assertOk()->assertJsonPath('total', 0);
    $this->getJson('/v1/negocio/cortes?desde='.now()->toDateString().'&hasta='.now()->subDay()->toDateString())
        ->assertUnprocessable()->assertJsonValidationErrors('hasta');

    $rojo = Pedidos::armar();
    $enRojo = corteAprobadoDe($rojo, 1, null, -1000000);
    Sanctum::actingAs(User::findOrFail($rojo->dueno->id));
    $this->getJson("/v1/negocio/cortes/{$enRojo}")->assertOk()->assertJsonPath('estado', 'en_rojo');
});

it('el administrador los ve solo con el permiso de la plata', function () {
    $e = Pedidos::armar();
    corteAprobadoDe($e, 1);

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $id = $this->postJson('/v1/negocio/equipo', [
        'name' => 'Admin Plata', 'email' => 'plata-'.uniqid().'@pruebas.vecipaya.com',
        'password' => 'ClaveSegura123', 'tiendas' => [$e->negocio->id],
    ])->assertCreated()->json('user_id');
    DB::table('users')->where('id', $id)->update(['must_change_password' => false]);
    $this->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => ['pedidos']])->assertOk();

    Sanctum::actingAs(User::findOrFail($id));
    $this->getJson('/v1/negocio/cortes')->assertForbidden()->assertJsonPath('permiso', 'plata');

    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    $this->putJson("/v1/negocio/equipo/{$id}/permisos", ['permisos' => ['plata']])->assertOk();
    Sanctum::actingAs(User::findOrFail($id));
    $this->getJson('/v1/negocio/cortes')->assertOk()->assertJsonPath('total', 1);
});
