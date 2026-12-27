<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

it('el borrador de hoy se retoma y dice desde cuándo está abierto', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 09:30:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);

    $id = $this->postJson('/v1/negocio/inventario/conteos')->assertCreated()
        ->assertJsonPath('conteo.vence_hoy', true)->assertJsonPath('conteo.vencio', false)->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $arroz->product_id, 'contado' => 8])->assertOk();

    // Ya de noche, en hora de Colombia, sigue siendo el mismo día.
    Carbon::setTestNow(Carbon::parse('2027-01-05 23:50:00', 'America/Bogota'));
    expect($this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id'))->toBe($id);
    $this->getJson('/v1/negocio/inventario/conteos')->assertOk()
        ->assertJsonPath('conteos.0.id', $id)->assertJsonPath('conteos.0.status', 'draft')
        ->assertJsonPath('conteos.0.vence_hoy', true)->assertJsonPath('conteos.0.productos', 1)
        ->assertJsonPath('conteos.0.abierto_at', fn (string $f) => Carbon::parse($f)->eq(Carbon::parse('2027-01-05 09:30:00', 'America/Bogota')));
});

it('el borrador de ayer se anula solo, sin borrarse, y aprobarlo o anotarlo da conteo_vencido', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 18:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = $this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $arroz->product_id, 'contado' => 3])->assertOk();

    Carbon::setTestNow(Carbon::parse('2027-01-06 00:05:00', 'America/Bogota'));
    $this->getJson("/v1/negocio/inventario/conteos/{$id}")->assertOk()
        ->assertJsonPath('conteo.status', 'cancelled')->assertJsonPath('conteo.vencio', true)
        ->assertJsonPath('conteo.vence_hoy', false)->assertJsonCount(1, 'conteo.renglones');

    $vencido = 'Ese conteo era de otro día y se anuló. Empieza uno nuevo.';
    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertStatus(422)
        ->assertJsonPath('code', 'conteo_vencido')->assertJsonPath('message', $vencido);
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $arroz->product_id, 'contado' => 4])
        ->assertStatus(422)->assertJsonPath('code', 'conteo_vencido');

    expect(DB::table('inventory_counts')->where('id', $id)->exists())->toBeTrue()
        ->and(DB::table('inventory_count_items')->where('inventory_count_id', $id)->count())->toBe(1)
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);

    // Empezar otro abre uno nuevo de hoy.
    $nuevo = $this->postJson('/v1/negocio/inventario/conteos')->assertCreated()->json('conteo.id');
    expect($nuevo)->not->toBe($id);
    $this->getJson('/v1/negocio/inventario/conteos')->assertOk()
        ->assertJsonPath('conteos.0.id', $nuevo)->assertJsonPath('conteos.1.vencio', true);
});

it('al aprobar un borrador de ayer sin abrirlo antes también se anula', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $id = $this->postJson('/v1/negocio/inventario/conteos')->json('conteo.id');
    $this->putJson("/v1/negocio/inventario/conteos/{$id}", ['products_id' => $arroz->product_id, 'contado' => 3])->assertOk();

    Carbon::setTestNow(Carbon::parse('2027-01-06 08:00:00', 'America/Bogota'));
    $this->postJson("/v1/negocio/inventario/conteos/{$id}/aprobar")->assertStatus(422)->assertJsonPath('code', 'conteo_vencido');
    expect(DB::table('inventory_counts')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);
});
