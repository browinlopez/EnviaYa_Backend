<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

const PAUTA = '/v1/admin/marketing';

it('un banner solo se crea en el carrusel del inicio, para la app y con acciones que la app abre', function () {
    Sanctum::actingAs(Personas::con(4));
    $base = ['title' => 'Aviso (prueba)', 'placement' => 'home_hero', 'platform' => 'app'];

    $this->postJson(PAUTA.'/banners', $base)->assertCreated();
    $this->postJson(PAUTA.'/banners', ['platform' => 'both'] + $base)->assertCreated();

    foreach (['home_strip', 'listing_inline', 'splash', 'web_home'] as $sitio) {
        $this->postJson(PAUTA.'/banners', ['placement' => $sitio] + $base)
            ->assertStatus(422)->assertJsonValidationErrors('placement');
    }
    $this->postJson(PAUTA.'/banners', ['platform' => 'web'] + $base)
        ->assertStatus(422)->assertJsonValidationErrors('platform');
    $this->postJson(PAUTA.'/banners', ['link_type' => 'product', 'link_value' => '12'] + $base)
        ->assertStatus(422)->assertJsonValidationErrors('link_type');
});

it('un banner viejo en otro sitio se sigue leyendo y se puede apagar sin moverlo', function () {
    Sanctum::actingAs(Personas::con(4));
    $id = DB::table('banners')->insertGetId([
        'title' => 'Franja vieja (prueba)', 'placement' => 'home_strip', 'platform' => 'web',
        'link_type' => 'product', 'link_value' => '7', 'priority' => 0, 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->getJson(PAUTA."/banners/{$id}")->assertOk()->assertJsonPath('placement', 'home_strip');
    $lista = $this->getJson(PAUTA.'/banners')->assertOk()->json();
    expect(collect($lista['data'] ?? $lista)->pluck('id'))->toContain($id);

    $this->putJson(PAUTA."/banners/{$id}", ['state' => false])->assertOk();
    $this->putJson(PAUTA."/banners/{$id}", ['placement' => 'splash'])->assertStatus(422);

    expect(DB::table('banners')->where('id', $id)->value('placement'))->toBe('home_strip')
        ->and((int) DB::table('banners')->where('id', $id)->value('status'))->toBe(0);
});

it('un destacado solo se crea en los primeros del inicio, y los viejos se siguen listando', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));
    $datos = ['business_id' => $e->negocio->id, 'starts_at' => now()->toDateString(), 'ends_at' => now()->addWeek()->toDateString()];

    foreach (['category_top', 'search_top'] as $sitio) {
        $this->postJson(PAUTA.'/featured', ['placement' => $sitio] + $datos)
            ->assertStatus(422)->assertJsonValidationErrors('placement');
    }

    $viejo = DB::table('featured_businesses')->insertGetId([
        'business_id' => $e->negocio->id, 'placement' => 'search_top', 'priority' => 0, 'paid_amount' => 0,
        'starts_at' => now()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(), 'status' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    $this->postJson(PAUTA.'/featured', ['placement' => 'home_top'] + $datos)->assertCreated();

    $lista = $this->getJson(PAUTA.'/featured')->assertOk()->json();
    expect(collect($lista['data'] ?? $lista)->pluck('id'))->toContain($viejo);
});

it('un destacado sin posición queda en los primeros del inicio y no revienta', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $id = (int) $this->postJson(PAUTA.'/featured', [
        'business_id' => $e->negocio->id, 'starts_at' => now()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated()->json('id');

    expect(DB::table('featured_businesses')->where('id', $id)->value('placement'))->toBe('home_top');
});
