<?php

declare(strict_types=1);

use App\Models\Promotion;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// La tienda limita una promoción a una categoría de su surtido: rebaja esos productos y no más.

function tiendaConLacteos(): array
{
    $e = Pedidos::armar();
    $lacteos = Surtido::categoria('Lácteos');
    DB::table('business_products')->where('id', $e->queso->id)->update(['category_id' => $lacteos->id]);

    return [$e, $lacteos];
}

function promoDeCategoria(Pedidos $e, ?int $categoria, array $extra = [])
{
    Sanctum::actingAs($e->dueno);

    return test()->postJson('/v1/negocio/promociones', $extra + [
        'texto' => 'Lácteos al 50 %', 'hasta' => 'semana', 'tipo' => 'porcentaje', 'porcentaje' => 50, 'categoria_id' => $categoria,
    ]);
}

it('la promoción de una categoría rebaja sus productos y no los demás', function () {
    [$e, $lacteos] = tiendaConLacteos();
    promoDeCategoria($e, $lacteos->id)->assertCreated()
        ->assertJsonPath('promocion.categoria.id', $lacteos->id)
        ->assertJsonPath('promocion.categoria.name', $lacteos->name);

    $id = (int) $e->pedir([
        Pedidos::unidades($e->arroz->product_id, 2),
        ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1],
    ])->assertCreated()->json('order.order_id');

    // El queso va al peso y el peso no entra al motor de promociones; el arroz no es lácteo.
    expect((float) DB::table('sales')->where('id', $id)->value('discount'))->toBe(0.0);
});

it('la promoción de una categoría alcanza a un producto por unidad de esa categoría', function () {
    [$e, $lacteos] = tiendaConLacteos();
    $leche = Surtido::oferta($e->negocio, 4000, 10);
    DB::table('business_products')->where('id', $leche->id)->update(['category_id' => $lacteos->id]);
    promoDeCategoria($e, $lacteos->id)->assertCreated();

    $id = (int) $e->pedir([
        Pedidos::unidades($e->arroz->product_id, 2),
        Pedidos::unidades($leche->product_id, 1),
    ])->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $id)->value('discount'))->toBe(2000.0);
});

it('no se puede escoger una categoría sin productos a la venta en la tienda', function () {
    $e = Pedidos::armar();

    promoDeCategoria($e, Surtido::categoria('Ferretería')->id)
        ->assertStatus(422)->assertJsonPath('reason', 'categoria_ajena');
});

it('con categoría los productos escogidos sobran', function () {
    [$e, $lacteos] = tiendaConLacteos();

    $promo = promoDeCategoria($e, $lacteos->id, ['productos' => [$e->arroz->product_id]])->assertCreated()->json('promocion');

    expect($promo['productos'])->toBe([]);
});

it('la vitrina marca solo los productos de la categoría', function () {
    [$e, $lacteos] = tiendaConLacteos();
    $leche = Surtido::oferta($e->negocio, 4000, 10);
    DB::table('business_products')->where('id', $leche->id)->update(['category_id' => $lacteos->id]);
    promoDeCategoria($e, $lacteos->id)->assertCreated();

    $promoDe = app(Promotion::class)->newQuery()->where('business_id', $e->negocio->id)->with('products')->first();

    expect($promoDe->alcanza((int) $leche->product_id, $lacteos->id))->toBeTrue()
        ->and($promoDe->alcanza((int) $e->arroz->product_id, null))->toBeFalse();
});
