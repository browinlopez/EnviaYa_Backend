<?php

declare(strict_types=1);

use App\Models\Comercial\Prospect;
use App\Models\Marketing\Coupon;
use App\Models\Marketing\Promoter;
use App\Models\Marketing\PromoterDownload;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

/** El impulsador con datos de pago y N descargas de hoy, cada una de un comprador distinto. */
function impulsadorConDescargas(int $cuantas, bool $conCuenta = true, string $codigo = 'IMP700'): Promoter
{
    $p = Promoter::create(['name' => 'Ana Paga', 'code' => $codigo, 'status' => 1] + ($conCuenta
        ? ['document_type' => 'CC', 'document_number' => '1012345678', 'payout_method' => 'nequi', 'payout_account' => '3015550099']
        : []));

    for ($i = 0; $i < $cuantas; $i++) {
        PromoterDownload::create(['promoter_id' => $p->id, 'user_id' => Personas::con(1)->getKey(), 'amount' => 2500, 'via' => 'codigo']);
    }

    return $p;
}

function generarCorteDeHoy(array $mas = [])
{
    $hoy = now('America/Bogota')->toDateString();

    return test()->postJson('/v1/admin/comercial/pagos', $mas + ['desde' => $hoy, 'hasta' => $hoy]);
}

/** Comprador con un pedido entregado hoy: la venta cerrada no se edita, se adelanta el reloj. */
function compradorQueCompro(): int
{
    $e = Pedidos::armar();
    $id = Flota::aceptado($e, 2);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $id, $e->domi);

    return (int) $e->vecino->getKey();
}

beforeEach(fn () => Ajustes::olvidar());
afterEach(fn () => Ajustes::olvidar());

it('la gerencia comercial genera el corte, una descarga no entra en dos y Contabilidad lo paga', function () {
    $p = impulsadorConDescargas(3);
    comoAreaComercial('comercial');

    $this->getJson('/v1/admin/comercial/pagos/pendientes')->assertOk()
        ->assertJsonPath('impulsadores.0.descargas', 3)->assertJsonPath('impulsadores.0.total', 7500);

    $id = generarCorteDeHoy()->assertCreated()->json('creados.0');
    generarCorteDeHoy()->assertCreated()->assertJsonPath('creados', []);
    expect(DB::table('promoter_downloads')->where('payout_id', $id)->count())->toBe(3)
        ->and(DB::table('promoter_payouts')->where('id', $id)->value('payout_account'))->toBe('3015550099');

    // La gerencia ve el corte pero no lo paga; Contabilidad sí.
    $this->postJson("/v1/admin/comercial/pagos/{$id}/pagado")->assertForbidden();
    comoAreaComercial('contabilidad');
    $this->getJson('/v1/admin/comercial/prospectos')->assertForbidden();
    $this->postJson('/v1/admin/comercial/pagos', ['desde' => '2026-01-01', 'hasta' => '2026-01-02'])->assertForbidden();
    $this->postJson("/v1/admin/comercial/pagos/{$id}/pagado", ['reference' => 'TRX-881'])->assertOk()
        ->assertJsonPath('corte.status', 'pagado')->assertJsonPath('corte.payment_reference', 'TRX-881');
    $this->postJson("/v1/admin/comercial/pagos/{$id}/pagado")->assertStatus(422);

    // Lo pagado ya salió de la cuenta: no se anula.
    comoAreaComercial('comercial');
    $this->postJson("/v1/admin/comercial/pagos/{$id}/anular")->assertStatus(422);
    expect($p->fresh()?->id)->toBe($p->id);
});

it('quien generó el corte no lo puede pagar aunque tenga los dos permisos', function () {
    impulsadorConDescargas(1);
    comoAreaComercial('sistema');

    $id = generarCorteDeHoy()->assertCreated()->json('creados.0');
    $this->postJson("/v1/admin/comercial/pagos/{$id}/pagado")->assertForbidden()
        ->assertJsonPath('message', 'Quien genera el corte no lo puede pagar: lo paga otra persona.');
});

it('sin documento o cuenta no hay corte, y anular uno pendiente libera sus descargas', function () {
    impulsadorConDescargas(2, false, 'IMP701');
    $con = impulsadorConDescargas(2, true, 'IMP702');
    comoAreaComercial('comercial');

    $r = generarCorteDeHoy()->assertCreated();
    expect($r->json('creados'))->toHaveCount(1)
        ->and($r->json('omitidos.0.motivo'))->toBe('Le faltan el documento o la cuenta de pago.');

    $id = $r->json('creados.0');
    $this->postJson("/v1/admin/comercial/pagos/{$id}/anular")->assertOk()->assertJsonPath('corte.status', 'anulado');
    expect(DB::table('promoter_downloads')->where('promoter_id', $con->id)->whereNull('payout_id')->count())->toBe(2);

    // Liberadas, entran en el siguiente corte.
    generarCorteDeHoy(['promoter_ids' => [$con->id]])->assertCreated()->assertJsonCount(1, 'creados');
    $this->get('/v1/admin/comercial/pagos/excel')->assertOk()->assertDownload();
});

it('el periodo no pasa de hoy y las áreas sin el módulo no ven cortes', function () {
    comoAreaComercial('comercial');
    $mañana = now('America/Bogota')->addDay()->toDateString();
    $this->postJson('/v1/admin/comercial/pagos', ['desde' => $mañana, 'hasta' => $mañana])
        ->assertStatus(422)->assertJsonValidationErrors('hasta');

    foreach (['marketing', 'sst', 'impulsadores'] as $area) {
        comoAreaComercial($area);
        $this->getJson('/v1/admin/comercial/pagos')->assertForbidden();
    }
});

it('la meta del impulsador sale de Ajustes salvo que tenga la suya', function () {
    Ajustes::guardar(['comercial.meta_impulsador_mes' => 40], null);
    [$u, $p] = impulsadorEnCampo('IMP703');

    $this->getJson('/v1/admin/comercial/captacion/mias')->assertOk()->assertJsonPath('impulsador.meta', 40);

    $p->forceFill(['monthly_goal' => 15])->save();
    $this->getJson('/v1/admin/comercial/captacion/mias')->assertOk()->assertJsonPath('impulsador.meta', 15);

    comoAreaComercial('comercial');
    $this->putJson("/v1/admin/impulsadores/{$p->id}", ['monthly_goal' => 25])->assertOk()->assertJsonPath('meta', 25);
    expect($u->getKey())->toBeInt();
});

it('el recordatorio queda en la bitácora, sale en «Para hoy» y se borra al descartar', function () {
    $asesor = comoAreaComercial('comercial');
    $id = captar('3015550301')->json('prospecto.id');
    $hoy = now('America/Bogota')->toDateString();

    $this->putJson("/v1/admin/comercial/prospectos/{$id}", ['next_contact_at' => $hoy, 'next_contact_note' => 'Llamar al dueño'])->assertOk();
    $this->putJson("/v1/admin/comercial/prospectos/{$id}", ['next_contact_at' => '2020-01-01'])
        ->assertStatus(422)->assertJsonValidationErrors('next_contact_at');

    expect(DB::table('prospect_events')->where('prospect_id', $id)->where('type', 'recordatorio')->count())->toBe(1);
    $this->getJson('/v1/admin/comercial/prospectos/para-hoy')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/v1/admin/comercial/prospectos?seguimiento=hoy')->assertOk()->assertJsonCount(1, 'data');

    // Otro asesor no ve recordatorios que no son suyos.
    Sanctum::actingAs(Personas::con(4, ['area' => 'asesores_comerciales']));
    $visibles = $this->getJson('/v1/admin/comercial/prospectos/para-hoy')->assertOk()->json('total');
    Sanctum::actingAs($asesor);

    $this->putJson("/v1/admin/comercial/prospectos/{$id}", ['stage' => 'descartado'])->assertOk();
    expect(Prospect::findOrFail($id)->next_contact_at)->toBeNull()
        ->and($visibles)->toBe(0);
    $this->getJson('/v1/admin/comercial/prospectos/para-hoy')->assertJsonPath('total', 0);
});

it('lista a quien lleva días sin comprar y le manda el cupón una sola vez cada 30 días', function () {
    $vecino = compradorQueCompro();
    comoAreaComercial('comercial');
    $this->getJson('/v1/admin/comercial/inactivos?dias=30')->assertOk()->assertJsonPath('summary.total', 0);
    $this->travel(40)->days();
    $cupon = Coupon::create(['code' => 'VUELVE10', 'type' => Coupon::TIPO_PORCENTAJE, 'value' => 10,
        'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'status' => 1]);
    comoAreaComercial('comercial');

    $this->getJson('/v1/admin/comercial/inactivos?dias=30')->assertOk()
        ->assertJsonPath('data.0.user_id', $vecino)->assertJsonPath('summary.total', 1);
    $this->getJson('/v1/admin/comercial/inactivos?dias=60')->assertOk()->assertJsonPath('summary.total', 0);
    $this->getJson('/v1/admin/comercial/inactivos/cupones')->assertOk()->assertJsonPath('0.code', 'VUELVE10');

    $ajeno = Personas::con(1)->getKey();
    $this->postJson('/v1/admin/comercial/inactivos/cupon', ['coupon_id' => $cupon->id, 'dias' => 30, 'user_ids' => [$vecino, $ajeno]])
        ->assertOk()->assertJsonPath('enviados', 1)->assertJsonPath('omitidos', 1);
    $this->postJson('/v1/admin/comercial/inactivos/cupon', ['coupon_id' => $cupon->id, 'dias' => 30, 'user_ids' => [$vecino]])
        ->assertOk()->assertJsonPath('enviados', 0);

    expect(DB::table('notifications')->where('user_id', $vecino)->where('type', 'cupon_de_regreso')->count())->toBe(1)
        ->and(DB::table('notifications')->where('user_id', $ajeno)->count())->toBe(0);
});

it('los clientes inactivos los ven Comercial y Marketing, que crea los cupones de regreso', function () {
    foreach (['gerencia', 'contabilidad', 'impulsadores'] as $area) {
        comoAreaComercial($area);
        $this->getJson('/v1/admin/comercial/inactivos')->assertForbidden();
    }

    comoAreaComercial('marketing');
    $this->getJson('/v1/admin/comercial/inactivos')->assertOk();
});

it('SST, Calidad y Contabilidad cargan los filtros sin ver los módulos de negocios ni conjuntos', function () {
    foreach (['sst', 'calidad', 'contabilidad'] as $area) {
        comoAreaComercial($area);
        $this->getJson('/v1/admin/reports-opciones')->assertOk()->assertJsonStructure(['negocios', 'conjuntos', 'tipos_de_negocio']);
    }
    // SST no tiene el módulo de negocios: antes ese 403 dejaba el filtro vacío.
    comoAreaComercial('sst');
    $this->getJson('/v1/admin/businesses')->assertForbidden();
    $this->getJson('/v1/admin/orders-opciones')->assertOk()->assertJsonStructure(['negocios']);
    comoAreaComercial('marketing');
    $this->getJson('/v1/admin/reports-opciones')->assertForbidden();
});
