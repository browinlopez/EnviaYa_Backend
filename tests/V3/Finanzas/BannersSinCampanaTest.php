<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

const PIEZAS = '/v1/admin/marketing';

function idsEnLaAppV3(string $lugar = 'home_strip'): array
{
    return collect(test()->getJson("/v1/ads/banners?placement={$lugar}&platform=app")->assertOk()->json())
        ->pluck('id')->all();
}

it('un banner sin campaña se publica y la app lo muestra si está encendido y en fechas', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = (int) $this->postJson(PIEZAS.'/banners', [
        'title' => 'Aviso de la central (prueba)', 'placement' => 'home_strip', 'platform' => 'app',
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated()->json('id');

    expect(DB::table('banners')->where('id', $id)->value('campaign_id'))->toBeNull()
        ->and(idsEnLaAppV3())->toContain($id);

    $this->getJson(PIEZAS."/banners/{$id}")->assertOk()
        ->assertJsonPath('campaign_id', null)->assertJsonPath('campaign_name', null);

    // Apagado o fuera de fechas, no sale.
    $this->putJson(PIEZAS."/banners/{$id}", ['state' => false])->assertOk();
    expect(idsEnLaAppV3())->not->toContain($id);

    $this->putJson(PIEZAS."/banners/{$id}", [
        'state' => true, 'starts_at' => now()->addDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertOk();
    expect(idsEnLaAppV3())->not->toContain($id);

    // Sin fechas manda solo el interruptor.
    $this->putJson(PIEZAS."/banners/{$id}", ['starts_at' => null, 'ends_at' => null])->assertOk();
    expect(idsEnLaAppV3())->toContain($id);
});

it('los que tienen campaña siguen sujetos a ella, y se puede quitar la campaña', function () {
    Sanctum::actingAs(Personas::con(4));
    $anunciante = (int) $this->postJson(PIEZAS.'/advertisers', ['name' => 'Marca (prueba)'])->assertCreated()->json('id');
    $campana = (int) $this->postJson(PIEZAS.'/campaigns', [
        'advertiser_id' => $anunciante, 'name' => 'Pausada (prueba)', 'objective' => 'traffic', 'state' => 2,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addMonth()->toDateString(),
    ])->assertCreated()->json('id');
    $id = (int) $this->postJson(PIEZAS.'/banners', [
        'campaign_id' => $campana, 'title' => 'Con campaña (prueba)', 'placement' => 'home_strip', 'platform' => 'app',
    ])->assertCreated()->json('id');

    expect(idsEnLaAppV3())->not->toContain($id);

    $this->putJson(PIEZAS."/banners/{$id}", ['campaign_id' => null])->assertOk();
    expect(idsEnLaAppV3())->toContain($id);

    $this->postJson(PIEZAS.'/banners', ['campaign_id' => 999999999, 'title' => 'Campaña inventada'])
        ->assertUnprocessable();
});

it('el resumen de marketing cuenta como vivos los banners sin campaña que la app entrega', function () {
    Sanctum::actingAs(Personas::con(4));
    $antes = (int) $this->getJson(PIEZAS.'/overview')->json('totals.banners_live');

    $this->postJson(PIEZAS.'/banners', ['title' => 'Vivo (prueba)', 'placement' => 'home_strip'])->assertCreated();

    expect((int) $this->getJson(PIEZAS.'/overview')->json('totals.banners_live'))->toBe($antes + 1);
});
