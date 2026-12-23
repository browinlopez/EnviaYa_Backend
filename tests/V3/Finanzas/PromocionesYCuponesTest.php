<?php

declare(strict_types=1);

use App\Models\Buyer\Buyer;
use App\Models\User;
use App\Services\ArmadoDelPedido;
use App\Services\EconomiaDelPedido;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// El vecino queda afiliado: las promociones le llegan a la clientela de la tienda.
function afiliarA(Pedidos $e, User $vecino): void
{
    DB::table('business_customers')->insert(['business_id' => $e->negocio->id, 'user_id' => $vecino->getKey()]);
}

function cuponDelPanel(array $datos): int
{
    Sanctum::actingAs(Personas::con(4));

    return (int) test()->postJson('/v1/admin/marketing/coupons', $datos + [
        'type' => 'percent', 'value' => 10, 'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated()->json('id');
}

it('el dueño crea y corrige su promoción; se aplica al pedir y cancelar devuelve el uso', function () {
    $e = Pedidos::armar();
    afiliarA($e, $e->vecino);
    Sanctum::actingAs($e->dueno);

    $r = $this->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz esta semana', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated()->assertJsonPath('promocion.tipo', 'porcentaje')->assertJsonPath('promocion.porcentaje', 20)
        ->assertJsonPath('promocion.usos', 0)->assertJsonPath('promocion.max_usos', null)
        ->assertJsonPath('promocion.productos.0.products_id', $e->arroz->product_id);
    $id = (int) $r->json('promocion.promotion_id');
    expect($r->json('message'))->toContain('1 cliente')
        ->and(DB::table('promotions')->where('id', $id)->first(['business_id', 'type', 'percentage_discount', 'status']))
        ->toEqual((object) ['business_id' => $e->negocio->id, 'type' => 'percentage', 'percentage_discount' => '20.00', 'status' => 1])
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'promocion')->count())->toBe(1);

    $this->putJson("/v1/negocio/promociones/{$id}", [
        'texto' => 'Lleva 3 arroces y paga 2', 'productos' => [$e->arroz->product_id], 'tipo' => 'nxm', 'lleva' => 3, 'paga' => 2,
        'max_usos' => 5,
    ])->assertOk()->assertJsonPath('promocion.tipo', 'nxm')->assertJsonPath('promocion.lleva', 3)
        ->assertJsonPath('promocion.regla_texto', 'Lleva 3, paga 2')->assertJsonPath('promocion.max_usos', 5);
    expect(DB::table('promotions')->where('id', $id)->first(['type', 'buy_quantity', 'pay_quantity', 'max_uses']))
        ->toEqual((object) ['type' => 'buy_x_pay_y', 'buy_quantity' => 3, 'pay_quantity' => 2, 'max_uses' => 5]);

    // La ficha de la tienda anuncia la promoción vigente.
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/businesses/show', ['busines_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()])
        ->assertOk()->assertJsonPath('promociones.0.promotion_id', $id)->assertJsonPath('promociones.0.regla', 'Lleva 3, paga 2');

    $pedido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)])->assertCreated()->json('order.order_id');
    expect(DB::table('sale_discounts')->where('sale_id', $pedido)->first(['type', 'promotion_id', 'amount', 'funding_source']))
        ->toEqual((object) ['type' => 'promotion', 'promotion_id' => $id, 'amount' => '3500.00', 'funding_source' => 'business'])
        ->and((float) DB::table('sales')->where('id', $pedido)->value('discount'))->toBe(3500.0);

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 1)
        ->assertJsonPath('promociones.0.productos.0.price', 3500);

    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$pedido}/cancel")->assertOk();

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones.0.usos', 0);
    expect(DB::table('sale_discounts')->where('sale_id', $pedido)->count())->toBe(1);

    $this->deleteJson("/v1/negocio/promociones/{$id}")->assertOk();
    expect(DB::table('promotions')->where('id', $id)->value('status'))->toBe(2)
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'promocion')->count())->toBe(0);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones', []);
});

it('la promoción agotada no rebaja, y quien llega tarde con la cotización vieja recibe un 422', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $id = (int) $this->postJson('/v1/negocio/promociones', [
        'texto' => 'Todo el arroz al 10%', 'tipo' => 'porcentaje', 'porcentaje' => 10, 'max_usos' => 1,
    ])->assertCreated()->json('promocion.promotion_id');

    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $economia = app(EconomiaDelPedido::class);
    [$precios, , $surtido] = $economia->preciosDelServidor($lineas, (int) $e->negocio->id);
    $vieja = $economia->calcular($lineas, $precios, null, (int) $e->vecino->getKey(), (int) $e->negocio->id, true, surtido: $surtido);
    expect($vieja['promociones'][0]['promotion_id'])->toBe($id);

    $primero = (int) $e->pedir($lineas)->assertCreated()->json('order.order_id');
    // Al 100: el arroz de 3.500 al 10 % = 3.150 → 3.200, −300 por unidad.
    expect((float) DB::table('sales')->where('id', $primero)->value('discount'))->toBe(600.0);

    $segundo = (int) $e->pedir($lineas)->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $segundo)->value('discount'))->toBe(0.0);

    $comprador = DB::table('buyers')->where('user_id', $e->vecino->getKey())->value('id');
    DB::beginTransaction();
    expect(fn () => app(ArmadoDelPedido::class)->guardar(
        Buyer::findOrFail($comprador), (int) $e->negocio->id, null, 1, $lineas, $precios, $vieja,
        false, null, true, null, (int) $e->vecino->getKey(), null, $surtido,
    ))->toThrow(RuntimeException::class, 'Todo el arroz al 10%');
    DB::rollBack();
});

it('el cupón cuenta sus usos en sale_discounts: tope por persona y total, y cancelar lo devuelve', function () {
    $e = Pedidos::armar();
    $otro = Pedidos::armar();
    $otro->negocio = $e->negocio;
    $tercero = Pedidos::armar();
    $tercero->negocio = $e->negocio;
    $id = cuponDelPanel(['code' => 'barrio10', 'max_uses' => 2, 'max_uses_per_user' => 1]);
    $linea = [Pedidos::unidades($e->arroz->product_id, 2)];

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ads/coupons/validate', ['code' => 'BARRIO10', 'subtotal' => 7000])->assertOk()
        ->assertJsonPath('valid', true)->assertJsonPath('discount', 700)->assertJsonPath('coupon_id', $id);

    $uno = (int) $e->pedir($linea, ['coupon_code' => 'barrio10'])->assertCreated()->json('order.order_id');
    expect(DB::table('sale_discounts')->where('sale_id', $uno)->first(['type', 'coupon_id', 'amount', 'funding_source']))
        ->toEqual((object) ['type' => 'coupon', 'coupon_id' => $id, 'amount' => '700.00', 'funding_source' => 'platform']);

    $e->pedir($linea, ['coupon_code' => 'barrio10'])->assertStatus(422)
        ->assertJsonPath('message', 'Ya usaste este cupón el número máximo de veces.');
    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ads/coupons/validate', ['code' => 'BARRIO10', 'subtotal' => 7000])->assertJsonPath('valid', false);

    $this->putJson("/v1/orders/{$uno}/cancel")->assertOk();
    $e->pedir($linea, ['coupon_code' => 'barrio10'])->assertCreated();
    $otro->pedir($linea, ['coupon_code' => 'barrio10'])->assertCreated();
    // Agotado responde como inexistente: decirlo confirmaría que el código es real.
    $tercero->pedir($linea, ['coupon_code' => 'barrio10'])->assertStatus(422)
        ->assertJsonPath('message', 'El cupón no existe o ya no está vigente.');

    Sanctum::actingAs(Personas::con(4));
    $lista = collect($this->getJson('/v1/admin/marketing/coupons')->assertOk()->json())->firstWhere('id', $id);
    expect($lista['uses_count'])->toBe(2)->and($lista['state'])->toBe(1)->and($lista['code'])->toBe('BARRIO10')
        ->and($lista)->not->toHaveKey('status');
    $canjes = $this->getJson("/v1/admin/marketing/coupons/{$id}/redemptions")->assertOk()->json();
    expect($canjes)->toHaveCount(3)->and(array_keys($canjes[0]))
        ->toEqualCanonicalizing(['id', 'order_id', 'discount', 'created_at', 'user_id', 'name', 'email']);

    // Ya canjeado no se borra; uno sin usos sí, y uno usado solo en cancelados se retira.
    $this->deleteJson("/v1/admin/marketing/coupons/{$id}")->assertStatus(422);
    $libre = cuponDelPanel(['code' => 'NADIE']);
    $this->deleteJson("/v1/admin/marketing/coupons/{$libre}")->assertOk();
    expect(DB::table('coupons')->where('id', $libre)->exists())->toBeFalse();
});

it('el cupón de envío gratis con tope no se aplica: no deja fila con qué contarse', function () {
    $e = Pedidos::armar();
    cuponDelPanel(['code' => 'ENVIOGRATIS', 'type' => 'free_shipping', 'value' => 0, 'max_uses' => 10]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['coupon_code' => 'ENVIOGRATIS'])->assertStatus(422)
        ->assertJsonPath('message', 'El cupón no existe o ya no está vigente.');
    $this->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id, 'products' => [Pedidos::unidades($e->arroz->product_id, 1)],
        'address_id' => $e->direccion->id, 'coupon_code' => 'NO-EXISTE'])->assertStatus(422)
        ->assertJsonPath('message', 'El cupón no existe o ya no está vigente.');
});

it('un dueño no ve, corrige ni retira la promoción de otra tienda', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $id = (int) $this->postJson('/v1/negocio/promociones', ['texto' => 'Pan caliente a las cuatro'])
        ->assertCreated()->json('promocion.promotion_id');

    [$otroDueno] = Tiendas::conDueno();
    Sanctum::actingAs($otroDueno);
    $this->getJson('/v1/negocio/promociones')->assertOk()->assertJsonPath('promociones', []);
    $this->putJson("/v1/negocio/promociones/{$id}", ['texto' => 'Ahora es mía'])->assertNotFound();
    $this->deleteJson("/v1/negocio/promociones/{$id}")->assertNotFound();
    $this->postJson('/v1/negocio/promociones', ['texto' => 'Con el arroz ajeno', 'productos' => [$e->arroz->product_id]])
        ->assertStatus(422)->assertJsonPath('reason', 'producto_ajeno');

    expect(DB::table('promotions')->where('id', $id)->first(['description', 'status']))
        ->toEqual((object) ['description' => 'Pan caliente a las cuatro', 'status' => 1]);
});

it('validar un cupón inexistente, agotado, de otra tienda o sin cómo contarse responde igual', function () {
    $e = Pedidos::armar();
    cuponDelPanel(['code' => 'UNAVEZ1', 'type' => 'fixed', 'value' => 1000, 'max_uses' => 1]);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['coupon_code' => 'UNAVEZ1'])->assertCreated();
    cuponDelPanel(['code' => 'SOLOAQUI', 'business_id' => $e->negocio->id]);
    cuponDelPanel(['code' => 'ENVIOTOPE', 'type' => 'free_shipping', 'value' => 0, 'max_uses' => 10]);

    $respuestas = collect(['NOEXISTE', 'UNAVEZ1', 'SOLOAQUI', 'ENVIOTOPE'])->map(fn ($code) => $this
        ->postJson('/v1/ads/coupons/validate', ['code' => $code, 'subtotal' => 20000])->assertOk()->json());

    expect($respuestas->unique()->count())->toBe(1)
        ->and($respuestas->first())->toBe(['valid' => false, 'message' => 'El cupón no existe o ya no está vigente.']);
});

it('probar códigos de cupón tiene tope por minuto', function () {
    foreach (range(1, 10) as $i) {
        $this->postJson('/v1/ads/coupons/validate', ['code' => "PRUEBA{$i}", 'subtotal' => 20000])->assertOk();
    }

    $this->postJson('/v1/ads/coupons/validate', ['code' => 'PRUEBA11', 'subtotal' => 20000])->assertStatus(429);
});

// Lo que manda el carrito de la app a `cotizar`, con o sin cupón.
function cotizarCon(Pedidos $e, ?string $codigo)
{
    Sanctum::actingAs($e->vecino);

    return test()->postJson('/v1/orders/cotizar', ['busines_id' => $e->negocio->id,
        'products' => [Pedidos::unidades($e->arroz->product_id, 2)], 'address_id' => $e->direccion->id,
        'coupon_code' => $codigo]);
}

it('cotizar con un cupón inexistente, agotado, de otra tienda o sin cómo contarse responde igual', function () {
    $e = Pedidos::armar();
    cuponDelPanel(['code' => 'UNAVEZ1', 'type' => 'fixed', 'value' => 1000, 'max_uses' => 1]);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['coupon_code' => 'UNAVEZ1'])->assertCreated();
    [, $otra] = Tiendas::conDueno();
    cuponDelPanel(['code' => 'AJENO', 'business_id' => $otra->getKey()]);
    cuponDelPanel(['code' => 'ENVIOTOPE', 'type' => 'free_shipping', 'value' => 0, 'max_uses' => 10]);

    $respuestas = collect(['NOEXISTE', 'UNAVEZ1', 'AJENO', 'ENVIOTOPE'])
        ->map(fn ($code) => cotizarCon($e, $code))
        ->map(fn ($r) => [$r->status(), $r->json()]);

    expect($respuestas->unique()->count())->toBe(1)
        ->and($respuestas->first())->toBe([422, ['message' => 'El cupón no existe o ya no está vigente.']]);
});

it('un cupón de la tienda conserva su mínimo, y uno válido cotiza con su descuento', function () {
    $e = Pedidos::armar();
    cuponDelPanel(['code' => 'GRANDE', 'type' => 'fixed', 'value' => 1000, 'min_order' => 500000]);
    cuponDelPanel(['code' => 'BUENO', 'type' => 'fixed', 'value' => 1000]);

    expect(cotizarCon($e, 'GRANDE')->assertStatus(422)->json('message'))->toContain('aplica desde');
    expect((float) cotizarCon($e, 'BUENO')->assertOk()->json('descuento_cupon'))->toBe(1000.0);
});

it('probar muchos cupones en la cotización se frena, también al pedir; el carrito normal no', function () {
    $e = Pedidos::armar();
    cuponDelPanel(['code' => 'BUENO', 'type' => 'fixed', 'value' => 1000]);

    // El carrito recotiza en cada cambio: un cupón que sí aplica nunca suma intentos.
    foreach (range(1, 15) as $i) {
        cotizarCon($e, 'BUENO')->assertOk();
    }
    foreach (range(1, 10) as $i) {
        cotizarCon($e, "PRUEBA{$i}")->assertStatus(422);
    }

    cotizarCon($e, 'BUENO')->assertStatus(429);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['coupon_code' => 'BUENO'])->assertStatus(429);
});
