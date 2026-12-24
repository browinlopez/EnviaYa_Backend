<?php

declare(strict_types=1);

use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// El panel ve el inventario y la caja de todas las tiendas, sin poder mover nada.
it('el traslado que deja el origen en negativo sale en el resumen, en negativos y en traslados', function () {
    [$dueno, $origen] = Tiendas::conDueno();
    $destino = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $destino->getKey());
    $arroz = Surtido::oferta($origen, 3500, 3);
    Sanctum::actingAs($dueno->fresh());
    $this->postJson('/v1/negocio/inventario/traslados', [
        'destino' => $destino->id, 'clave' => 'p-1', 'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 5]],
    ], ['X-Negocio' => (string) $origen->id])->assertCreated();

    Sanctum::actingAs(Personas::con(4));
    $tienda = collect($this->getJson('/v1/admin/tiendas/inventario')->assertOk()->json('data'))
        ->firstWhere('business_id', (int) $origen->id);
    expect($tienda['negativos'])->toBe(1)->and($tienda['traslados_en_camino'])->toBe(1);

    $this->getJson('/v1/admin/tiendas/inventario/negativos?business_id='.$origen->id)->assertOk()
        ->assertJsonPath('data.0.products_id', (int) $arroz->product_id)->assertJsonPath('data.0.saldo', -2);
    $this->getJson('/v1/admin/tiendas/inventario/traslados?estado=enviado')->assertOk()
        ->assertJsonPath('data.0.origen.id', (int) $origen->id)->assertJsonPath('data.0.destino.id', (int) $destino->id);
    $this->getJson("/v1/admin/tiendas/{$origen->id}/movimientos")->assertOk();
    $this->getJson("/v1/admin/tiendas/{$origen->id}/existencias?filtro=negativos")->assertOk();
});

it('la caja que quedó abierta de ayer se marca y el Cierre del día se lee de cualquier tienda', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'America/Bogota'));
    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/tiendas/cajas?abiertas=1&business_id='.$negocio->id)->assertOk()
        ->assertJsonPath('data.0.abierta_de_otro_dia', true)->assertJsonPath('data.0.closed_at', null);
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/cierre-del-dia?fecha=2026-12-02")->assertOk()
        ->assertJsonStructure(['data']);
    $this->getJson('/v1/admin/tiendas/999999/cierre-del-dia')->assertNotFound();
    expect(DB::table('cash_register_sessions')->where('business_id', $negocio->id)->count())->toBe(1);
});

it('sin el módulo de negocios no se ve nada', function () {
    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/admin/tiendas/inventario')->assertForbidden();
    $this->getJson('/v1/admin/tiendas/cajas')->assertForbidden();
});
