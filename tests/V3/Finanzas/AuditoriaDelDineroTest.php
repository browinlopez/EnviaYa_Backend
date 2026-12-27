<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\Payout;
use App\Models\Operacion\Settlement;
use App\Models\Operacion\SettlementAdjustment;
use App\Models\Operacion\StoreCredit;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Lo que mueve plata queda en Auditoría con quién lo hizo: cortes, ajustes, giros y cupos de fiado.

beforeEach(fn () => config(['audit.console' => true]));

function rastroDelDinero(string $tipo, int $id, string $evento): ?object
{
    return DB::table('audit.audits_panel')->where('auditable_type', $tipo)->where('auditable_id', $id)
        ->where('event', $evento)->orderByDesc('id')->first();
}

it('aprobar un corte, ajustarlo y girarle queda en Auditoría con quién', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    $contabilidad = Personas::con(4);
    Sanctum::actingAs($contabilidad);
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', ['type' => 'business', 'target_id' => $e->negocio->id,
        'period_start' => $hoy, 'period_end' => $hoy])->assertCreated()->json('id');

    $ajuste = (int) $this->postJson("/v1/admin/settlements/{$liq}/adjustments", ['amount' => 500, 'reason' => 'Bono olvidado'])
        ->assertCreated()->json('adjustment_id');
    $this->putJson("/v1/admin/settlements/{$liq}", ['state' => 1])->assertOk();
    $this->postJson("/v1/admin/settlements/{$liq}/payouts", ['amount' => 1000, 'reference' => 'TR-AUD-1', 'channel' => 'nequi'])
        ->assertCreated();
    $giro = (int) DB::table('payouts')->where('settlement_id', $liq)->value('id');

    $creado = rastroDelDinero(Settlement::class, $liq, 'created');
    $aprobado = rastroDelDinero(Settlement::class, $liq, 'updated');
    $delAjuste = rastroDelDinero(SettlementAdjustment::class, $ajuste, 'created');
    $delGiro = rastroDelDinero(Payout::class, $giro, 'created');

    expect($creado)->not->toBeNull()->and((int) $creado->user_id)->toBe($contabilidad->getKey())
        ->and($aprobado)->not->toBeNull()->and(json_decode($aprobado->new_values, true))->toMatchArray(['status' => 'approved'])
        ->and($delAjuste)->not->toBeNull()->and(json_decode($delAjuste->new_values, true))->toMatchArray(['reason' => 'Bono olvidado'])
        ->and($delGiro)->not->toBeNull()->and((int) $delGiro->user_id)->toBe($contabilidad->getKey());
});

it('cambiar el cupo de fiado de un cliente queda en Auditoría con antes y después', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 1000000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);

    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
    $cupo = (int) StoreCredit::where('business_id', $e->negocio->id)->where('user_id', $e->vecino->getKey())->value('id');

    $cambio = rastroDelDinero(StoreCredit::class, $cupo, 'updated');
    expect($cambio)->not->toBeNull()->and((int) $cambio->user_id)->toBe($e->dueno->getKey())
        ->and((float) json_decode($cambio->old_values, true)['credit_limit'])->toBe(20000.0)
        ->and((float) json_decode($cambio->new_values, true)['credit_limit'])->toBe(50000.0);
});
