<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\User;
use App\Services\Negocios\DuenosDelNegocio;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

/** @return array{0: User, 1: Business, 2: Business} */
function duenoConDosTiendas(): array
{
    [$dueno, $origen] = Tiendas::conDueno();
    $destino = Tiendas::crear();
    app(DuenosDelNegocio::class)->vincular((int) $dueno->getKey(), (int) $destino->getKey());
    Sanctum::actingAs($dueno->fresh());

    return [$dueno, $origen, $destino];
}

it('enviar saca del origen, recibir menos deja el faltante y el destino nuevo lo recibe inactivo', function () {
    [, $origen, $destino] = duenoConDosTiendas();
    $arroz = Surtido::oferta($origen, 3500, 3);
    DB::table('business_products')->where('id', $arroz->id)->update(['avg_cost' => 1500]);
    $desdeOrigen = ['X-Negocio' => (string) $origen->id];
    $desdeDestino = ['X-Negocio' => (string) $destino->id];

    $this->getJson('/v1/negocio/inventario/traslados', $desdeOrigen)->assertOk()
        ->assertJsonPath('destinos.0.id', (int) $destino->id);

    $envio = ['destino' => $destino->id, 'clave' => 't-1', 'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 5]]];
    $t = $this->postJson('/v1/negocio/inventario/traslados', $envio, $desdeOrigen)->assertCreated()
        ->assertJsonPath('traslado.status', 'enviado')->assertJsonPath('traslado.lineas.0.costo', 1500)
        ->assertJsonPath('traslado.costo_total', 7500)->json('traslado');
    $this->postJson('/v1/negocio/inventario/traslados', $envio, $desdeOrigen)->assertOk()->assertJsonPath('repetido', true);

    // Sale aunque solo había 3: el stock es control, no candado.
    expect((float) Surtido::saldo($arroz)->on_hand)->toBe(-2.0);
    $this->getJson('/v1/negocio/inventario/traslados/por-recibir', $desdeDestino)->assertOk()->assertJsonPath('por_recibir', 1);
    $this->getJson('/v1/negocio/inventario/traslados/por-recibir', $desdeOrigen)->assertOk()->assertJsonPath('por_recibir', 0);

    $this->postJson("/v1/negocio/inventario/traslados/{$t['id']}/recibir", [], $desdeOrigen)->assertConflict();
    $this->postJson("/v1/negocio/inventario/traslados/{$t['id']}/recibir", ['lineas' => [['id' => $t['lineas'][0]['id'], 'cantidad' => 4]]], $desdeDestino)
        ->assertOk()->assertJsonPath('traslado.status', 'recibido')->assertJsonPath('traslado.lineas.0.recibido', 4)
        ->assertJsonPath('traslado.lineas.0.faltante', 1)->assertJsonPath('traslado.con_faltante', true);
    $this->postJson("/v1/negocio/inventario/traslados/{$t['id']}/recibir", [], $desdeDestino)->assertOk()->assertJsonPath('repetido', true);
    $this->postJson("/v1/negocio/inventario/traslados/{$t['id']}/cancelar", [], $desdeOrigen)->assertConflict();

    $nueva = DB::table('business_products')->where('business_id', $destino->id)->where('product_id', $arroz->product_id)->first();
    expect($nueva->is_active)->toBeFalse()
        ->and((float) $nueva->price)->toBe(3500.0)
        ->and((float) $nueva->avg_cost)->toBe(1500.0)
        ->and((float) DB::table('inventory_stocks')->where('business_product_id', $nueva->id)->value('on_hand'))->toBe(4.0);

    $sale = $this->getJson("/v1/negocio/inventario/movimientos?producto={$arroz->product_id}", $desdeOrigen)->json('movimientos.0');
    $entra = $this->getJson("/v1/negocio/inventario/movimientos?producto={$arroz->product_id}", $desdeDestino)->json('movimientos.0');
    expect($sale)->toMatchArray(['tipo' => 'adjustment_out', 'motivo' => 'traslado', 'cantidad' => -5, 'referencia' => ['tipo' => 'traslado', 'id' => $t['id']]])
        ->and($entra)->toMatchArray(['tipo' => 'adjustment_in', 'motivo' => 'traslado', 'cantidad' => 4, 'referencia' => ['tipo' => 'traslado', 'id' => $t['id']]]);
});

it('recibir promedia el costo del destino y cancelar devuelve todo al origen', function () {
    [, $origen, $destino] = duenoConDosTiendas();
    $arroz = Surtido::oferta($origen, 3500, 10);
    DB::table('business_products')->where('id', $arroz->id)->update(['avg_cost' => 2000]);
    $enDestino = Surtido::oferta($destino, 3600, 10, producto: $arroz->product);
    DB::table('business_products')->where('id', $enDestino->id)->update(['avg_cost' => 1000]);
    $desdeOrigen = ['X-Negocio' => (string) $origen->id];
    $desdeDestino = ['X-Negocio' => (string) $destino->id];

    $t = $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $destino->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 10]]], $desdeOrigen)->assertCreated()->json('traslado.id');
    $this->postJson("/v1/negocio/inventario/traslados/{$t}/recibir", [], $desdeDestino)->assertOk();
    // (10 × 1000 + 10 × 2000) / 20 = 1500
    expect((float) DB::table('business_products')->where('id', $enDestino->id)->value('avg_cost'))->toBe(1500.0)
        ->and((float) Surtido::saldo($enDestino)->on_hand)->toBe(20.0);

    $otro = $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $destino->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 4]]], $desdeOrigen)->json('traslado.id');
    expect((float) Surtido::saldo($arroz)->on_hand)->toBe(-4.0);
    $this->postJson("/v1/negocio/inventario/traslados/{$otro}/cancelar", [], $desdeDestino)->assertOk()
        ->assertJsonPath('traslado.status', 'cancelado');
    $this->postJson("/v1/negocio/inventario/traslados/{$otro}/cancelar", [], $desdeOrigen)->assertOk()->assertJsonPath('repetido', true);
    $this->postJson("/v1/negocio/inventario/traslados/{$otro}/recibir", [], $desdeDestino)->assertConflict();
    expect((float) Surtido::saldo($arroz)->on_hand)->toBe(0.0);
});

it('solo entre tiendas del mismo dueño y con la misma forma de vender', function () {
    [, $origen, $destino] = duenoConDosTiendas();
    [, $ajena] = Tiendas::conDueno();
    $arroz = Surtido::oferta($origen, 3500, 5);
    $queso = Surtido::oferta($origen, 9000, 5, ['sale_unit' => 'libra']);
    Surtido::oferta($destino, 9000, 0, [], $queso->product);
    $desdeOrigen = ['X-Negocio' => (string) $origen->id];

    $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $ajena->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 1]]], $desdeOrigen)->assertForbidden();
    $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $origen->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 1]]], $desdeOrigen)->assertUnprocessable();
    $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $destino->id,
        'lineas' => [['products_id' => $queso->product_id, 'cantidad' => 1]]], $desdeOrigen)->assertUnprocessable();
    expect((float) Surtido::saldo($arroz)->on_hand)->toBe(5.0)
        ->and(DB::table('inventory_transfers')->where('from_business_id', $origen->id)->count())->toBe(0);

    $t = $this->postJson('/v1/negocio/inventario/traslados', ['destino' => $destino->id,
        'lineas' => [['products_id' => $arroz->product_id, 'cantidad' => 1]]], $desdeOrigen)->assertCreated()->json('traslado.id');

    // Otra persona, dueña de una tienda ajena, no ve el traslado.
    [$extrano] = Tiendas::conDueno();
    Sanctum::actingAs($extrano);
    $this->getJson("/v1/negocio/inventario/traslados/{$t}")->assertNotFound();
    $this->postJson("/v1/negocio/inventario/traslados/{$t}/cancelar")->assertNotFound();
});
