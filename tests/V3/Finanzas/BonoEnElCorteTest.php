<?php

declare(strict_types=1);

use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Ajustes::olvidar());

it('el corte dice cuánto bono de bienvenida puso VeciPa\'Ya y a la tienda le liquida el precio entero', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true], null);
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    $bono = (float) DB::table('sale_discounts')->where('sale_id', $id)->where('type', 'welcome')->value('amount');
    expect($bono)->toBeGreaterThan(0.0);
    $venta = DB::table('sales')->where('id', $id)->first();

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', ['type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy])
        ->assertCreated()->json('id');

    $this->getJson("/v1/admin/settlements/{$liq}")->assertOk()
        ->assertJsonPath('welcome_bonus', number_format($bono, 2, '.', ''))
        ->assertJsonPath('platform_discounts', '0.00')
        ->assertJsonPath('discounts', '0.00')
        ->assertJsonPath('items.0.net', number_format((float) $venta->subtotal - (float) $venta->platform_fee, 2, '.', ''));
});

it('sin bono el corte lo reporta en cero', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', ['type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy])
        ->assertCreated()->json('id');

    $this->getJson("/v1/admin/settlements/{$liq}")->assertJsonPath('welcome_bonus', '0.00');
});
