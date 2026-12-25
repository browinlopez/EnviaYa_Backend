<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Panel\FechasDelPanel;
use Tests\V3\Ventas\Pedidos;

// Dos periodos: uno que incluye hoy y otro que terminó en 2020.
function vigenciasDelPanel(): array
{
    return [
        ['starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString()],
        ['starts_at' => '2020-01-01', 'ends_at' => '2020-01-31'],
    ];
}

it('campañas: la que corrió en otro periodo no sale', function () {
    Sanctum::actingAs(Personas::con(4));
    $anunciante = (int) $this->postJson('/v1/admin/marketing/advertisers', ['name' => 'Gaseosas del Valle'])
        ->assertCreated()->json('id');
    [$vigente, $vencida] = array_map(fn ($v) => (int) $this->postJson('/v1/admin/marketing/campaigns', $v + [
        'advertiser_id' => $anunciante, 'name' => 'Pauta '.uniqid(),
    ])->assertCreated()->json('id'), vigenciasDelPanel());

    $ids = collect($this->getJson('/v1/admin/marketing/campaigns?'.FechasDelPanel::hoy())->assertOk()->json())
        ->pluck('id');

    expect($ids)->toContain($vigente)->not->toContain($vencida);
});

it('cupones: el que solo valía en otro periodo no sale', function () {
    Sanctum::actingAs(Personas::con(4));
    [$vigente, $vencido] = array_map(fn ($v) => (int) $this->postJson('/v1/admin/marketing/coupons', $v + [
        'code' => 'RANGO'.random_int(1000, 9999).uniqid(), 'type' => 'percent', 'value' => 10,
    ])->assertCreated()->json('id'), vigenciasDelPanel());

    $ids = collect($this->getJson('/v1/admin/marketing/coupons?'.FechasDelPanel::hoy())->assertOk()->json())
        ->pluck('id');

    expect($ids)->toContain($vigente)->not->toContain($vencido);
});

it('destacados: el que estuvo en vitrina en otro periodo no sale', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    [$vigente, $vencido] = array_map(fn ($v) => (int) $this->postJson('/v1/admin/marketing/featured', $v + [
        'business_id' => $e->negocio->id, 'placement' => 'home_top',
    ])->assertCreated()->json('id'), vigenciasDelPanel());

    $ids = collect($this->getJson('/v1/admin/marketing/featured?'.FechasDelPanel::hoy())->assertOk()->json())
        ->pluck('id');

    expect($ids)->toContain($vigente)->not->toContain($vencido);
});

it('promociones: la que rigió en otro periodo no sale', function () {
    $e = Pedidos::armar();
    DB::table('business_customers')->insert(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $crear = fn () => (int) $this->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated()->json('promocion.promotion_id');
    $vigente = $crear();
    $vencida = $crear();
    DB::table('promotions')->where('id', $vencida)->update(['start_date' => '2020-01-01', 'end_date' => '2020-01-31']);
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson("/v1/admin/promociones?business_id={$e->negocio->id}&".FechasDelPanel::hoy())
        ->assertOk()->json('data'))->pluck('id');

    expect($ids)->toContain($vigente)->not->toContain($vencida);
});
