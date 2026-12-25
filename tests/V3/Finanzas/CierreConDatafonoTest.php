<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Support\ComisionDeBold;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Datafono;
use Tests\V3\Ventas\Pedidos;

// Lo cobrado con el datáfono entra por Bold, como el QR: fuera de la caja y en el corte.
beforeEach(function () {
    Ajustes::olvidar();
    Datafono::falso();
});

afterEach(fn () => Ajustes::olvidar());

/** @return array{0: Pedidos, 1: int, 2: int} */
function diaConEfectivoYDatafono(): array
{
    $e = Pedidos::armar();
    Datafono::guardar($e->negocio->id, 'SERIAL-A', $e->domi);

    $efectivo = Datafono::enCamino($e, null, 1);
    Flota::entregar($e, $efectivo, $e->domi);
    $pendiente = (float) DB::table('sales')->where('id', $efectivo)->value('total');
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/efectivo/'.Flota::domiId($e->domi).'/entregas', ['amount' => $pendiente])->assertCreated();

    $datafono = Datafono::enCamino($e);
    Flota::como($e->domi);
    test()->postJson("/v1/domiciliaries/pedidos/{$datafono}/cobro-datafono")->assertCreated();
    Datafono::avisar(Datafono::aviso("DAT-{$datafono}"))->assertOk();
    Flota::entregar($e, $datafono, $e->domi);

    return [$e, $efectivo, $datafono];
}

it('el cierre pone el datáfono fuera de la caja, con el QR, y la tienda no lo debe tener en efectivo', function () {
    [$e, $efectivo, $datafono] = diaConEfectivoYDatafono();

    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    $pedidos = collect($c['pedidos'])->keyBy('order_id');
    // El efectivo va con su domicilio, que la tienda tiene en la caja y el corte le resta.
    $enEfectivo = (float) DB::table('sales')->where('id', $efectivo)->value('total');

    expect($pedidos[$datafono]['forma'])->toBe('qr')
        ->and($pedidos[$efectivo]['forma'])->toBe('efectivo')
        ->and((float) $c['por_forma']['qr']['total'])->toBe(7000.0)
        ->and((float) $c['caja']['debes_tener'])->toBe($enEfectivo)
        ->and((float) $c['fuera_de_caja'])->toBe(7000.0);

    $comision = round(10500 * (float) Ajustes::valor('operacion.comision_plataforma'), 2);
    expect((float) $c['te_liquida'])->toBe(round(10500 - $comision - $enEfectivo, 2));
});

it('el corte de la tienda le liquida lo del datáfono como lo del QR', function () {
    [$e, , $datafono] = diaConEfectivoYDatafono();
    Sanctum::actingAs($e->dueno);
    $teLiquida = (float) $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json('te_liquida');

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->json('id');

    expect(DB::table('settlement_items')->where('settlement_id', $liq)->where('sale_id', $datafono)->exists())->toBeTrue()
        ->and((float) DB::table('settlements')->where('id', $liq)->value('net_payable'))->toBe($teLiquida);
});

it('la comisión del datáfono sale de su propia tarifa en Ajustes', function () {
    Ajustes::guardar(['pasarela.bold_datafono_porcentaje' => 0.025, 'pasarela.bold_datafono_fijo' => 300, 'pasarela.bold_iva' => 0.19], null);

    expect(ComisionDeBold::estimar(8, 40000))->toBe(round((40000 * 0.025 + 300) * 1.19, 2))
        ->and(array_keys(Ajustes::todos()))->toContain('pasarela.bold_datafono_porcentaje', 'pasarela.bold_datafono_fijo');
});
