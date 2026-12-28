<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// El interruptor del panel apaga el módulo entero, no solo la pantalla de Aliados.
function apagarModulo(int $negocioId, string $modulo, bool $encendido = false): void
{
    Sanctum::actingAs(Personas::con(4));
    test()->putJson("/v1/admin/tiendas/{$negocioId}/modulos", ['modulos' => [$modulo => $encendido], 'motivo' => 'Prueba'])
        ->assertOk();
}

it('con el fiado apagado el comprador no puede pagar con crédito y la deuda sigue', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();

    apagarModulo($e->negocio->id, 'creditos');

    Sanctum::actingAs($e->vecino);
    $this->getJson("/v1/creditos/tienda/{$e->negocio->id}")->assertOk()->assertJsonPath('puede_usar', false);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertStatus(422);

    expect((float) DB::table('v_store_credit_balances')->where('business_id', $e->negocio->id)->value('balance'))
        ->toBeGreaterThan(0.0);

    apagarModulo($e->negocio->id, 'creditos', true);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated();
});

it('con las promociones apagadas ninguna rebaja el carrito ni sale en la vitrina', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', [
        'texto' => '20% de descuento en el arroz', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated();
    $carrito = ['busines_id' => $e->negocio->id, 'pickup' => true, 'products' => [Pedidos::unidades($e->arroz->product_id, 2)]];

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/cotizar', $carrito)->assertOk()->assertJsonPath('descuento_promo', 1400);

    apagarModulo($e->negocio->id, 'promociones');

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/orders/cotizar', $carrito)->assertOk()->assertJsonPath('descuento_promo', 0);
    $this->postJson('/v1/businesses/show', ['busines_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()])
        ->assertOk()->assertJsonCount(0, 'promociones');
});

it('con los domiciliarios apagados la tienda no sube ni ve sus documentos', function () {
    $e = Pedidos::armar();
    apagarModulo($e->negocio->id, 'domiciliarios');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/domiciliarios/1/documentos', [])->assertForbidden()->assertJsonPath('code', 'modulo_apagado');
    $this->get('/v1/negocio/domiciliarios/1/documentos/soat/archivo')->assertForbidden();
});
