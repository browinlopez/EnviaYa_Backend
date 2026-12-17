<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

function promocionDeLaTienda(Pedidos $e): int
{
    DB::table('business_customers')->insert(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated()->json('promocion.promotion_id');
}

it('la central lista las promociones de las tiendas con su negocio y sus usos', function () {
    $e = Pedidos::armar();
    $id = promocionDeLaTienda($e);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/promociones')->assertOk()
        ->assertJsonPath('data.0.id', $id)
        ->assertJsonPath('data.0.business_name', $e->negocio->name)
        ->assertJsonPath('data.0.tipo', 'porcentaje')
        ->assertJsonPath('data.0.estado', 'enviada')
        ->assertJsonPath('data.0.usos', 0)
        ->assertJsonPath('data.0.destinatarios', 1);

    $this->getJson('/v1/admin/promociones?estado=retirada')->assertOk()->assertJsonPath('data', []);
    $this->getJson('/v1/admin/promociones?estado=otro')->assertStatus(422);
});

it('retirarla desde la central la quita de la campana y no se retira dos veces', function () {
    $e = Pedidos::armar();
    $id = promocionDeLaTienda($e);
    expect(DB::table('notifications')->where('type', 'promocion')->count())->toBe(1);

    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/promociones/{$id}/retirar")->assertOk()->assertJsonPath('estado', 'retirada');

    expect(DB::table('promotions')->where('id', $id)->value('status'))->toBe(2)
        ->and(DB::table('notifications')->where('type', 'promocion')->count())->toBe(0);

    $this->postJson("/v1/admin/promociones/{$id}/retirar")->assertStatus(422);
    $this->postJson('/v1/admin/promociones/999999/retirar')->assertNotFound();

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/admin/promociones/{$id}/retirar")->assertForbidden();
});
