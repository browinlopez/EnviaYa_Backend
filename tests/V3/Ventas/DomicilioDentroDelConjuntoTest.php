<?php

declare(strict_types=1);

use App\Models\Comercial\Prospect;
use App\Services\Ajustes;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// La tienda en un conjunto: sus vecinos pagan el domicilio del conjunto, no el de la distancia.

function conjuntoParaDomicilio(): int
{
    return Conjunto::armar()->id;
}

// El vecino pasa a vivir en ese conjunto, a tantos kilómetros al norte de la tienda.
function viveEnElConjunto(Pedidos $e, int $conjunto, float $km = 0.5): void
{
    $c = new Conjunto;
    $c->id = $conjunto;
    $e->direccion = $c->direccion($e->vecino, '1', '101');
    $e->direccion->update(['latitude' => Tiendas::LAT + $km / 111.19493, 'longitude' => Tiendas::LNG]);
}

function tarifasDelConjunto(): void
{
    Ajustes::guardar([
        'operacion.tarifa_domicilio' => 1500, 'operacion.radio_base_km' => 1.5, 'operacion.paso_km' => 1,
        'operacion.paso_precio' => 1000, 'operacion.radio_maximo_km' => 6,
        'operacion.bono_bienvenida_activo' => false, 'operacion.tarifa_mismo_conjunto' => 1000,
    ], null);
}

/** @param array<string, mixed> $extra */
function cotizarDomicilio(Pedidos $e, array $extra = []): TestResponse
{
    Sanctum::actingAs($e->vecino);

    return test()->postJson('/v1/orders/cotizar', $extra + [
        'busines_id' => $e->negocio->id, 'address_id' => $e->direccion->id,
        'products' => [Pedidos::unidades($e->arroz->product_id, 1)],
    ]);
}

beforeEach(function () {
    Ajustes::olvidar();
    Bold::falso();
    tarifasDelConjunto();
});

afterEach(fn () => Ajustes::olvidar());

it('dentro del mismo conjunto el domicilio cuesta la tarifa del conjunto, aunque esté lejos, y así queda en el pedido', function () {
    $e = Pedidos::armar();
    $conjunto = conjuntoParaDomicilio();
    $e->negocio->update(['complex_id' => $conjunto]);
    // A 3 km por distancia costaría $3.500.
    viveEnElConjunto($e, $conjunto, 3);

    $cotizado = cotizarDomicilio($e)->assertOk()->assertJsonPath('mismo_conjunto', true)->json();
    expect((float) $cotizado['domicilio'])->toBe(1000.0);

    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['expected_total' => $cotizado['total']])
        ->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $venta)->value('delivery_fee'))->toBe(1000.0)
        ->and(DB::table('sales')->where('id', $venta)->value('same_complex_delivery'))->toBeTrue();

    // Entregado, el reporte por conjunto lo cuenta entre vecinos.
    $e->mover($e->dueno, $venta, 2)->assertOk();
    $e->mover($e->dueno, $venta, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $venta, $e->domi);
    Sanctum::actingAs(Personas::con(4));
    $reporte = test()->getJson('/v1/admin/reports/complexes')->assertOk()->json();
    $fila = collect($reporte['complexes'])->firstWhere('complex_id', $conjunto);
    expect($fila['between_neighbors'])->toBe(1)
        ->and((float) $fila['between_neighbors_revenue'])->toBe(1000.0)
        ->and($reporte['totals']['between_neighbors'])->toBeGreaterThanOrEqual(1);
});

it('en otro conjunto o sin conjunto rige la tarifa por distancia', function () {
    $e = Pedidos::armar();
    $e->negocio->update(['complex_id' => conjuntoParaDomicilio()]);
    $sinConjunto = $e->direccion;
    $sinConjunto->update(['latitude' => Tiendas::LAT + 3 / 111.19493]);
    viveEnElConjunto($e, conjuntoParaDomicilio(), 3);

    expect((float) cotizarDomicilio($e)->assertOk()->assertJsonPath('mismo_conjunto', false)->json('domicilio'))->toBe(3500.0);

    $e->direccion = $sinConjunto;
    expect((float) cotizarDomicilio($e)->assertOk()->json('domicilio'))->toBe(3500.0);
});

it('la tienda sin conjunto cobra por distancia aunque el vecino viva en uno', function () {
    $e = Pedidos::armar();
    viveEnElConjunto($e, conjuntoParaDomicilio());

    expect((float) cotizarDomicilio($e)->assertOk()->assertJsonPath('mismo_conjunto', false)->json('domicilio'))->toBe(1500.0);
});

it('la tarifa del conjunto se cambia desde el panel y no reescribe pedidos viejos; recogiendo no paga', function () {
    $e = Pedidos::armar();
    $conjunto = conjuntoParaDomicilio();
    $e->negocio->update(['complex_id' => $conjunto]);
    viveEnElConjunto($e, $conjunto);
    $cotizado = cotizarDomicilio($e)->assertOk()->json();
    $vieja = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['expected_total' => $cotizado['total']])
        ->assertCreated()->json('order.order_id');

    Ajustes::guardar(['operacion.tarifa_mismo_conjunto' => 800], null);
    Ajustes::olvidar();

    expect((float) cotizarDomicilio($e)->assertOk()->json('domicilio'))->toBe(800.0)
        ->and((float) DB::table('sales')->where('id', $vieja)->value('delivery_fee'))->toBe(1000.0)
        ->and((float) cotizarDomicilio($e, ['pickup' => true, 'address_id' => null])->assertOk()->json('domicilio'))->toBe(0.0);
});

it('el admin pone y quita el conjunto de la tienda, y uno que no existe no entra', function () {
    $e = Pedidos::armar();
    $conjunto = conjuntoParaDomicilio();
    Sanctum::actingAs(Personas::con(4));

    expect(collect(test()->getJson('/v1/admin/businesses/complex-options')->assertOk()->json())->pluck('id'))
        ->toContain($conjunto);
    test()->putJson("/v1/admin/businesses/{$e->negocio->id}", ['complex_id' => $conjunto])->assertOk()
        ->assertJsonPath('complex_id', $conjunto);
    expect((int) DB::table('businesses')->where('id', $e->negocio->id)->value('complex_id'))->toBe($conjunto);

    test()->putJson("/v1/admin/businesses/{$e->negocio->id}", ['complex_id' => 999999999])->assertStatus(422);
    test()->putJson("/v1/admin/businesses/{$e->negocio->id}", ['complex_id' => null])->assertOk();
    expect(DB::table('businesses')->where('id', $e->negocio->id)->value('complex_id'))->toBeNull();
});

it('el tendero escoge su conjunto en Mi negocio con el buscador', function () {
    $e = Pedidos::armar();
    $conjunto = conjuntoParaDomicilio();
    $nombre = DB::table('residential_complexes')->where('id', $conjunto)->value('name');
    Sanctum::actingAs($e->dueno);

    test()->getJson('/v1/negocio/conjuntos?buscar='.urlencode(substr($nombre, -6)))->assertOk()
        ->assertJsonPath('data.0.id', $conjunto);

    test()->putJson('/v1/negocio/me', ['name' => $e->negocio->name, 'complex_id' => $conjunto])->assertOk()
        ->assertJsonPath('business.complex_id', $conjunto)
        ->assertJsonPath('business.complex_name', $nombre);
});

it('el listado de tiendas con el conjunto del vecino muestra la tarifa del conjunto', function () {
    $e = Pedidos::armar();
    $conjunto = conjuntoParaDomicilio();
    $e->negocio->update(['complex_id' => $conjunto]);
    Sanctum::actingAs($e->vecino);

    $lejos = ['lat' => Tiendas::LAT + 3 / 111.19493, 'lng' => Tiendas::LNG];
    $tarifa = fn (array $q) => collect(test()->getJson('/v1/businesses/index?'.http_build_query($q))->assertOk()->json('businesses'))
        ->firstWhere('business_id', (int) $e->negocio->id)['delivery_fee'] ?? null;

    expect((float) $tarifa($lejos + ['complex_id' => $conjunto]))->toBe(1000.0)
        ->and((float) $tarifa($lejos))->toBe(3500.0);
});

it('la tienda creada desde un prospecto queda en su conjunto y el prospecto se cierra enlazado', function () {
    $conjunto = conjuntoParaDomicilio();
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);
    $prospecto = Prospect::create([
        'kind' => 'tienda', 'source' => 'calle', 'stage' => 'interesado', 'name' => 'Don Pedro',
        'business_name' => 'Minimercado La 80', 'complex_id' => $conjunto, 'captured_by' => $admin->getKey(),
        'captured_at' => now(), 'data_consent_at' => now(),
    ]);

    $id = test()->postJson('/v1/admin/businesses', ['name' => 'Minimercado La 80', 'type' => 1, 'prospect_id' => $prospecto->id])
        ->assertCreated()->json('busines_id');

    expect((int) DB::table('businesses')->where('id', $id)->value('complex_id'))->toBe($conjunto)
        ->and($prospecto->fresh())->stage->toBe('activo')->converted_business_id->toBe($id)
        ->and(DB::table('prospect_events')->where('prospect_id', $prospecto->id)->where('type', 'conversion')->exists())->toBeTrue();

    $fila = collect(test()->getJson('/v1/admin/comercial/prospectos?per_page=100')->assertOk()->json('data'))->firstWhere('id', $prospecto->id);
    expect($fila['converted_business_name'])->toBe('Minimercado La 80');

    // El mismo prospecto no da para una segunda tienda, ni uno de comprador para ninguna.
    test()->postJson('/v1/admin/businesses', ['name' => 'Otra', 'type' => 1, 'prospect_id' => $prospecto->id])
        ->assertStatus(422)->assertJsonValidationErrors('prospect_id');
    $comprador = Prospect::create(['kind' => 'comprador', 'source' => 'calle', 'stage' => 'captado', 'name' => 'Vecino', 'captured_by' => $admin->getKey(), 'captured_at' => now(), 'data_consent_at' => now()]);
    test()->postJson('/v1/admin/businesses', ['name' => 'Otra', 'type' => 1, 'prospect_id' => $comprador->id])->assertStatus(422);
});

it('si el editor escoge otro conjunto o ninguno, manda el editor y no el prospecto', function () {
    $conjunto = conjuntoParaDomicilio();
    $admin = Personas::con(4);
    Sanctum::actingAs($admin);
    $prospecto = Prospect::create([
        'kind' => 'tienda', 'source' => 'calle', 'stage' => 'captado', 'name' => 'Doña Luz',
        'complex_id' => $conjunto, 'captured_by' => $admin->getKey(), 'captured_at' => now(), 'data_consent_at' => now(),
    ]);

    $id = test()->postJson('/v1/admin/businesses', ['name' => 'Tienda Luz', 'type' => 1, 'prospect_id' => $prospecto->id, 'complex_id' => null])
        ->assertCreated()->json('busines_id');

    expect(DB::table('businesses')->where('id', $id)->value('complex_id'))->toBeNull();
});
