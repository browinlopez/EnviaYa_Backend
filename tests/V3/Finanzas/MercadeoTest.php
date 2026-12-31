<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

const MERCADEO = '/v1/admin/marketing';

/** @return array{0: int, 1: int, 2: int} anunciante, campaña y banner creados por el panel */
function piezaDelPanel(): array
{
    $anunciante = (int) test()->postJson(MERCADEO.'/advertisers', ['name' => 'Gaseosas del Valle', 'contact_email' => 'ventas@gaseosas.test'])
        ->assertCreated()->json('id');
    $campana = (int) test()->postJson(MERCADEO.'/campaigns', [
        'advertiser_id' => $anunciante, 'name' => 'Verano', 'objective' => 'traffic', 'budget' => 500000, 'state' => 1,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addMonth()->toDateString(),
    ])->assertCreated()->json('id');
    $banner = (int) test()->postJson(MERCADEO.'/banners', [
        'campaign_id' => $campana, 'title' => 'Refresca tu tarde', 'placement' => 'home_hero', 'platform' => 'both', 'priority' => 5,
    ])->assertCreated()->json('id');

    return [$anunciante, $campana, $banner];
}

it('el panel arma anunciante, campaña y banner; la app lo ve, anota vistas y el resumen las cuenta', function () {
    Sanctum::actingAs(Personas::con(4));
    [$anunciante, $campana, $banner] = piezaDelPanel();

    $this->putJson(MERCADEO."/advertisers/{$anunciante}", ['contact_phone' => '3001234567'])->assertOk();
    expect(collect($this->getJson(MERCADEO.'/advertisers')->assertOk()->json())->firstWhere('id', $anunciante))
        ->toMatchArray(['state' => 1, 'campaigns_count' => 1, 'contact_phone' => '3001234567']);
    $this->getJson(MERCADEO.'/campaigns?state=1')->assertOk()->assertJsonPath('0.id', $campana)->assertJsonPath('0.state', 1)
        ->assertJsonPath('0.banners_count', 1)->assertJsonPath('0.advertiser_name', 'Gaseosas del Valle');
    $this->getJson(MERCADEO."/banners/{$banner}")->assertOk()->assertJsonPath('state', 1)->assertJsonPath('campaign_name', 'Verano');

    $this->getJson('/v1/ads/banners?placement=home_hero&platform=app')->assertOk()->assertJsonPath('0.id', $banner)
        ->assertJsonPath('0.title', 'Refresca tu tarde');
    $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression', 'platform' => 'app'])->assertNoContent();
    $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'click', 'platform' => 'app'])->assertNoContent();
    expect(DB::table('banner_events')->where('banner_id', $banner)->orderBy('id')->pluck('event_date')->unique()->all())
        ->toBe([now()->toDateString()])
        ->and(DB::table('banners')->where('id', $banner)->first(['impressions_count', 'clicks_count']))
        ->toEqual((object) ['impressions_count' => 1, 'clicks_count' => 1]);

    $this->getJson(MERCADEO."/banners/{$banner}/metrics?range=7")->assertOk()->assertJsonPath('totals.clicks', 1)
        ->assertJsonPath('series.6.day', now()->toDateString())->assertJsonPath('series.6.impressions', 1);
    $r = $this->getJson(MERCADEO.'/overview?range=7')->assertOk();
    expect($r->json('totals.impressions'))->toBeGreaterThanOrEqual(1)->and($r->json('totals.banners_live'))->toBeGreaterThanOrEqual(1)
        ->and(collect($r->json('series'))->firstWhere('day', now()->toDateString())['clicks'])->toBeGreaterThanOrEqual(1);

    // Con eventos el banner se retira (la cascada borraría su historial); sin ellos se borra.
    $this->deleteJson(MERCADEO."/banners/{$banner}")->assertOk()->assertJsonPath('message', 'Banner eliminado.');
    expect(DB::table('banners')->where('id', $banner)->value('status'))->toBe(-1)
        ->and(DB::table('banner_events')->where('banner_id', $banner)->count())->toBe(2);
    $this->getJson(MERCADEO."/banners/{$banner}")->assertNotFound();
    expect(collect($this->getJson(MERCADEO.'/banners')->json())->pluck('id'))->not->toContain($banner);
    $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'click'])->assertNoContent();
    expect(DB::table('banner_events')->where('banner_id', $banner)->count())->toBe(2);

    $vacio = (int) $this->postJson(MERCADEO.'/banners', ['campaign_id' => $campana, 'title' => 'Sin uso'])->assertCreated()->json('id');
    $this->deleteJson(MERCADEO."/banners/{$vacio}")->assertOk();
    expect(DB::table('banners')->where('id', $vacio)->exists())->toBeFalse();

    $this->deleteJson(MERCADEO."/campaigns/{$campana}")->assertStatus(422);
    $this->deleteJson(MERCADEO."/advertisers/{$anunciante}")->assertStatus(422);
});

it('el panel destaca un negocio sin pisar fechas y la app lo lista; un cupón usado solo en cancelados se retira', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $datos = ['business_id' => $e->negocio->id, 'placement' => 'home_top', 'paid_amount' => 80000,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString()];

    $id = (int) $this->postJson(MERCADEO.'/featured', $datos)->assertCreated()->json('id');
    $this->postJson(MERCADEO.'/featured', $datos)->assertStatus(422);
    $this->getJson(MERCADEO.'/featured')->assertOk()->assertJsonPath('0.business_name', $e->negocio->name)->assertJsonPath('0.state', 1);
    $this->getJson('/v1/ads/featured?placement=home_top')->assertOk()->assertJsonPath('0.featured_id', $id)
        ->assertJsonPath('0.busines_id', $e->negocio->id)->assertJsonPath('0.type', 1);

    $e->negocio->update(['state' => false]);
    $this->getJson('/v1/ads/featured?placement=home_top')->assertOk()->assertJsonCount(0);
    $this->putJson(MERCADEO."/featured/{$id}", ['priority' => 9])->assertOk();
    $this->deleteJson(MERCADEO."/featured/{$id}")->assertOk();
    expect(DB::table('featured_businesses')->where('id', $id)->exists())->toBeFalse();

    $e->negocio->update(['state' => true]);
    $cupon = (int) $this->postJson(MERCADEO.'/coupons', ['code' => 'UNAVEZ', 'type' => 'fixed', 'value' => 1000,
        'starts_at' => now()->toDateString(), 'ends_at' => now()->addDay()->toDateString()])->assertCreated()->json('id');
    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['coupon_code' => 'UNAVEZ'])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$pedido}/cancel")->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $this->deleteJson(MERCADEO."/coupons/{$cupon}")->assertOk()->assertJsonPath('message', 'Cupón eliminado.');
    expect(DB::table('coupons')->where('id', $cupon)->value('status'))->toBe(-1);
    $this->putJson(MERCADEO."/coupons/{$cupon}", ['state' => 1])->assertNotFound();
    expect(collect($this->getJson(MERCADEO.'/coupons')->json())->pluck('id'))->not->toContain($cupon);
    $this->postJson('/v1/ads/coupons/validate', ['code' => 'UNAVEZ', 'subtotal' => 5000])->assertJsonPath('valid', false);
});

it('la campaña push segmenta por conjunto, rol, municipio y compras, y se envía una sola vez', function () {
    $conjunto = Conjunto::armar();
    $residente = $conjunto->vecino('1', '101');
    $mudado = $conjunto->vecino('2', '202');
    DB::table('complex_unit_memberships')->where('user_id', $mudado->getKey())->update(['ended_at' => now()]);
    $e = Pedidos::armar();
    Pedidos::armar();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();
    Sanctum::actingAs(Personas::con(4));

    $vistaPrevia = fn (array $segmento) => $this->postJson(MERCADEO.'/push/preview', ['segment' => $segmento])->assertOk()->json('recipients');

    // Solo quien vive ahí hoy y está confirmado: el que se mudó ya no recibe lo del conjunto.
    expect($vistaPrevia(['complexes' => [$conjunto->id]]))->toBe(1)
        ->and($vistaPrevia(['complexes' => [$conjunto->id], 'roles' => [2]]))->toBe(0)
        ->and($vistaPrevia(['roles' => [2], 'only_with_orders' => true]))->toBe(0)
        ->and($vistaPrevia(['complexes' => [$conjunto->id], 'only_with_orders' => true]))->toBe(0);
    $conCompras = $vistaPrevia(['only_with_orders' => true, 'roles' => [1]]);
    expect($conCompras)->toBeGreaterThanOrEqual(1);
    $municipio = (int) DB::table('municipalities')->orderBy('id')->value('id');
    DB::table('user_addresses')->where('user_id', $residente->getKey())->update(['municipality_id' => $municipio]);
    expect($vistaPrevia(['complexes' => [$conjunto->id], 'municipalities' => [$municipio]]))->toBe(1);

    $id = (int) $this->postJson(MERCADEO.'/push', ['title' => 'Hola vecinos', 'body' => 'Llegó la promo',
        'segment' => ['complexes' => [$conjunto->id]]])->assertCreated()->json('id');
    $this->putJson(MERCADEO."/push/{$id}", ['state' => 1, 'body' => 'Llegó la promo del conjunto'])->assertOk();
    $this->getJson(MERCADEO.'/push')->assertOk()->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.state', 1);

    $this->postJson(MERCADEO."/push/{$id}/send")->assertOk()->assertJsonPath('recipients', 1);
    expect(DB::table('push_campaigns')->where('id', $id)->first(['status', 'recipients_count']))
        ->toEqual((object) ['status' => 2, 'recipients_count' => 1]);
    $this->postJson(MERCADEO."/push/{$id}/send")->assertStatus(422);
    $this->putJson(MERCADEO."/push/{$id}", ['title' => 'Otra'])->assertStatus(422);
    $this->postJson(MERCADEO."/push/{$id}/cancel")->assertStatus(422);

    $otra = (int) $this->postJson(MERCADEO.'/push', ['title' => 'Borrador', 'body' => 'x'])->assertCreated()->json('id');
    $this->postJson(MERCADEO."/push/{$otra}/cancel")->assertOk();
    $this->postJson(MERCADEO."/push/{$otra}/send")->assertStatus(422);
});

it('la superficie pública solo ve banners vigentes de su sitio y el panel exige su rol', function () {
    Sanctum::actingAs(Personas::con(4));
    [, $campana, $banner] = piezaDelPanel();
    $this->putJson(MERCADEO."/banners/{$banner}", ['target_roles' => [3]])->assertOk();
    $this->putJson(MERCADEO."/campaigns/{$campana}", ['state' => 2])->assertOk();

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/ads/banners?placement=home_hero')->assertOk()->assertJsonCount(0);
    $this->getJson(MERCADEO.'/coupons')->assertForbidden();
    [$dueno] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    $this->postJson(MERCADEO.'/advertisers', ['name' => 'Intruso'])->assertForbidden();
});

it('repetir la vista o el clic desde el mismo dispositivo no infla el banner, y pasada la ventana cuenta', function () {
    Sanctum::actingAs(Personas::con(4));
    [, , $banner] = piezaDelPanel();

    foreach (range(1, 5) as $_) {
        $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression'])->assertNoContent();
        $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'click'])->assertNoContent();
    }
    expect(DB::table('banners')->where('id', $banner)->first(['impressions_count', 'clicks_count']))
        ->toEqual((object) ['impressions_count' => 1, 'clicks_count' => 1])
        ->and(DB::table('banner_events')->where('banner_id', $banner)->count())->toBe(2);

    $this->travel(11)->minutes();
    $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression'])->assertNoContent();
    expect(DB::table('banners')->where('id', $banner)->value('impressions_count'))->toBe(2);
});

it('dos personas cuentan cada una y el registro de eventos tiene tope por dispositivo', function () {
    Sanctum::actingAs(Personas::con(4));
    [, , $banner] = piezaDelPanel();

    foreach ([Personas::con(1), Personas::con(1)] as $persona) {
        Sanctum::actingAs($persona);
        $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression'])->assertNoContent();
    }
    expect(DB::table('banners')->where('id', $banner)->value('impressions_count'))->toBe(2);

    foreach (range(2, 120) as $_) {
        $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression']);
    }
    $this->postJson("/v1/ads/banners/{$banner}/track", ['type' => 'impression'])->assertStatus(429);
});
