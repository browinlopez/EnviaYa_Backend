<?php

declare(strict_types=1);

use App\Models\Product\ProductBusiness;
use App\Queries\ProductosDelPanel;
use App\Services\CatalogoDeProductos;
use App\Services\Inventario\CantidadInvalida;
use App\Services\Inventario\InventarioV3;
use App\Services\Inventario\UnidadQueNoCambia;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('la oferta nace con su saldo inicial como un movimiento de apertura, con autor', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $oferta = Surtido::oferta($negocio, 3500, 12, autor: (int) $dueno->getKey());

    $movimientos = Surtido::movimientos($oferta);

    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(12.0)
        ->and($movimientos)->toHaveCount(1)
        ->and($movimientos[0]->movement_type)->toBe('opening')
        ->and($movimientos[0]->event_key)->toBe('apertura')
        ->and((int) $movimientos[0]->created_by)->toBe((int) $dueno->getKey())
        ->and($oferta->amount)->toBe(12)
        ->and($oferta->sale_unit)->toBe('unidad')
        ->and($oferta->price)->toBe('3500.00');
});

it('«tengo N» sube, baja y llega a cero con ajustes; repetir no mueve nada', function () {
    $negocio = Tiendas::crear();
    $oferta = Surtido::oferta($negocio, 2000, 12);
    $inventario = app(InventarioV3::class);

    $inventario->ajustarA($oferta, 20, null);
    $inventario->ajustarA($oferta, 5, null);
    $inventario->ajustarA($oferta, 0, null);
    $repetido = $inventario->ajustarA($oferta, 0, null);

    $tipos = array_map(fn ($m) => [$m->movement_type, (float) $m->quantity_delta], Surtido::movimientos($oferta));

    expect($tipos)->toBe([
        ['opening', 12.0], ['adjustment_in', 8.0], ['adjustment_out', -15.0], ['adjustment_out', -5.0],
    ])
        ->and($repetido)->toBeNull()
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(0.0)
        ->and($oferta->fresh()->amount)->toBe(0);

    // Con clave propia (un reintento de la misma petición) el segundo no entra.
    $inventario->ajustarA($oferta, 7, null, 'pedido-de-prueba-1');
    $inventario->ajustarA($oferta, 9, null, 'pedido-de-prueba-1');
    expect(Surtido::movimientos($oferta))->toHaveCount(5)
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(7.0);
});

it('la libra se guarda en gramos con porción mínima de media libra y se lee otra vez como libra', function () {
    $negocio = Tiendas::crear();
    $oferta = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra']);
    $fila = DB::table('business_products')->where('id', $oferta->id)->first();

    expect($fila->sale_unit)->toBe('g')->and($fila->display_unit)->toBe('lb')
        ->and((float) $fila->price)->toBe(18.0)->and((float) $fila->min_qty)->toBe(250.0)
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(3000.0)
        ->and($oferta->sale_unit)->toBe('libra')->and($oferta->price)->toBe('9000.00')
        ->and($oferta->min_qty)->toBe('0.500')->and($oferta->stock_weight)->toBe('6.000')
        ->and($oferta->amount)->toBe(0);

    // Media libra de saldo son 250 g; el gramo se guarda tal cual.
    app(InventarioV3::class)->ajustarA($oferta, 2.5, null);
    $gramo = Surtido::oferta($negocio, 30, 750, ['sale_unit' => 'gramo']);

    expect((float) Surtido::saldo($oferta)->on_hand)->toBe(1250.0)
        ->and($gramo->sale_unit)->toBe('gramo')->and($gramo->stock_weight)->toBe('750.000')
        ->and(DB::table('business_products')->where('id', $gramo->id)->value('display_unit'))->toBeNull();
});

it('lo que se vende por unidad no admite saldos con decimales, ni en el servicio ni en la base', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 1000, 3);

    expect(fn () => app(InventarioV3::class)->ajustarA($oferta, 2.5, null))->toThrow(CantidadInvalida::class);

    $error = null;
    try {
        DB::transaction(fn () => DB::table('inventory_movements')->insert([
            'business_product_id' => $oferta->id, 'movement_type' => 'adjustment_in',
            'quantity_delta' => 0.5, 'event_key' => 'medio',
        ]));
    } catch (QueryException $e) {
        $error = $e->getCode();
    }

    expect($error)->toBe('23514')->and((float) Surtido::saldo($oferta)->on_hand)->toBe(3.0);
});

it('una oferta con existencias cambia de unidad: el saldo viejo sale y el nuevo entra en la medida nueva', function () {
    $negocio = Tiendas::crear();
    $catalogo = app(CatalogoDeProductos::class);
    $conSaldo = Surtido::oferta($negocio, 1000, 5);
    $sinSaldo = Surtido::oferta($negocio, 1000, 0);
    $gramos = Surtido::oferta($negocio, 20, 1000, ['sale_unit' => 'gramo']);

    $aLibra = $catalogo->agregarATienda((int) $negocio->id, (int) $conSaldo->product_id, 15000, 3, ['sale_unit' => 'libra']);
    $tipos = collect(Surtido::movimientos($conSaldo))->map(fn ($m) => [$m->movement_type, (float) $m->quantity_delta])->all();

    expect($aLibra->sale_unit)->toBe('libra')->and($aLibra->price)->toBe('15000.00')->and($aLibra->stock_weight)->toBe('3.000')
        ->and(DB::table('inventory_stocks')->where('business_product_id', $conSaldo->id)->value('unit_code'))->toBe('g')
        ->and($tipos)->toBe([['opening', 5.0], ['adjustment_out', -5.0], ['adjustment_in', 1500.0]]);

    $kilo = $catalogo->agregarATienda((int) $negocio->id, (int) $sinSaldo->product_id, 4000, 2.5, ['sale_unit' => 'kg']);
    // Como en MySQL, el número del precio no cambia con la unidad; el saldo sí se convierte.
    $libra = $catalogo->agregarATienda((int) $negocio->id, (int) $gramos->product_id, null, null, ['sale_unit' => 'libra']);

    expect($kilo->sale_unit)->toBe('kg')->and($kilo->stock_weight)->toBe('2.500')
        ->and($libra->sale_unit)->toBe('libra')->and($libra->price)->toBe('20.00')
        ->and($libra->stock_weight)->toBe('2.000');
});

it('con el producto en un pedido sin entregar la unidad no cambia, y lo ya vendido guarda la suya', function () {
    $e = Pedidos::armar();
    $catalogo = app(CatalogoDeProductos::class);
    Sanctum::actingAs($e->vecino);
    $venta = $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 1])->assertCreated()->json('order.order_id');

    expect(fn () => $catalogo->agregarATienda((int) $e->negocio->id, (int) $e->arroz->product_id, null, null, ['sale_unit' => 'kg']))
        ->toThrow(UnidadQueNoCambia::class);

    // Entregado o cancelado ya no frena: la línea vieja sigue diciendo «por unidad».
    $this->putJson("/v1/orders/{$venta}/cancel", ['motivo' => 'prueba'])->assertOk();
    $kilo = $catalogo->agregarATienda((int) $e->negocio->id, (int) $e->arroz->product_id, 4000, 1.5, ['sale_unit' => 'kg']);

    expect($kilo->sale_unit)->toBe('kg')
        ->and(DB::table('sale_items')->where('business_product_id', $e->arroz->id)->value('sale_unit'))->toBe('unit');
});

it('una línea de venta no puede llevar otra unidad que la de su oferta', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->vecino);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 1])->assertCreated();

    expect(fn () => DB::table('sale_items')->where('business_product_id', $e->arroz->id)->update(['sale_unit' => 'kg']))
        ->toThrow(QueryException::class);
});

it('el vencimiento es un solo lote por oferta y lo vencido deja de ser vendible', function () {
    $negocio = Tiendas::crear();
    $oferta = Surtido::oferta($negocio, 4200, 10);
    $inventario = app(InventarioV3::class);

    $inventario->fijarVencimiento($oferta, now()->addDays(5)->toDateString(), null);
    $inventario->fijarVencimiento($oferta, now()->subDay()->toDateString(), null);

    $lotes = DB::table('inventory_batches')->where('business_product_id', $oferta->id)->get();
    $vista = $inventario->saldo((int) $oferta->id);
    [, $linea] = Surtido::venta($oferta, 1);

    expect($lotes)->toHaveCount(1)->and($lotes[0]->lot_code)->toBe('unico')
        ->and($vista['fisico'])->toBe(10.0)->and($vista['vendible'])->toBe(0.0)
        ->and(ProductBusiness::find($oferta->id)->amount)->toBe(0)
        ->and(ProductBusiness::find($oferta->id)->expiration_date)->toBe(now()->subDay()->toDateString())
        ->and(DB::table('inventory_movements')->where('business_product_id', $oferta->id)->whereNull('batch_id')
            ->sum('quantity_delta'))->toEqual(0)
        ->and(ProductBusiness::find($oferta->id)->amount)->toBe(0);

    // Un pedido no se frena por saldo (ADR-005): aparta sin el lote vencido y lo vendible baja de cero.
    $inventario->reservar($linea);
    expect(DB::table('inventory_reservations')->where('sale_item_id', $linea)->value('batch_id'))->toBeNull()
        ->and($inventario->saldo((int) $oferta->id)['vendible'])->toBe(-1.0);
});

it('apartar, soltar y descontar mueven reservado y físico; el pedido puede apartar de más', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 2000, 10);
    $inventario = app(InventarioV3::class);
    [$venta, $linea] = Surtido::venta($oferta, 4);

    $inventario->reservar($linea);
    expect((float) Surtido::saldo($oferta)->reserved)->toBe(4.0)
        ->and(ProductBusiness::find($oferta->id)->amount)->toBe(6);

    expect($inventario->liberar($linea))->toBe(1)
        ->and((float) Surtido::saldo($oferta)->reserved)->toBe(0.0);

    $inventario->reservar($linea);
    [, $grande] = Surtido::venta($oferta, 7);
    $inventario->reservar($grande);
    expect((float) Surtido::saldo($oferta)->reserved)->toBe(11.0)
        ->and(ProductBusiness::find($oferta->id)->amount)->toBe(-1);
    $inventario->liberar($grande);

    Surtido::confirmar($venta);
    expect($inventario->consumir($linea, null))->toBe(1);

    $saldo = Surtido::saldo($oferta);
    $venta = collect(Surtido::movimientos($oferta))->firstWhere('movement_type', 'sale');

    expect((float) $saldo->on_hand)->toBe(6.0)->and((float) $saldo->reserved)->toBe(0.0)
        ->and((float) $venta->quantity_delta)->toBe(-4.0)
        ->and(DB::table('inventory_reservations')->where('sale_item_id', $linea)->pluck('status')->all())
        ->toBe(['released', 'consumed']);
});

it('el runtime no escribe el saldo a mano: ni lo cambia ni lo crea con existencias', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 1000, 5);
    $sinFila = Surtido::oferta(Tiendas::crear(), 1000, 0);

    $intentar = function (callable $escribir): ?string {
        try {
            DB::transaction($escribir);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    };

    expect($intentar(fn () => DB::table('inventory_stocks')->where('business_product_id', $oferta->id)
        ->update(['on_hand' => 999])))->toBe('42501')
        ->and($intentar(fn () => DB::table('inventory_stocks')->where('business_product_id', $oferta->id)->delete()))
        ->toBe('42501')
        ->and($intentar(fn () => DB::table('inventory_stocks')->insert([
            'business_product_id' => $sinFila->id, 'unit_code' => 'unit', 'on_hand' => 50,
        ])))->toBe('23514')
        ->and((float) Surtido::saldo($oferta)->on_hand)->toBe(5.0);
});

it('cambiar el precio deja su historial, escrito por el trigger', function () {
    $oferta = Surtido::oferta(Tiendas::crear(), 1000, 1);
    $oferta->fill(app(CatalogoDeProductos::class)->columnasDeLaOferta($oferta, 1200, []))->save();

    $historial = DB::table('product_price_history')->where('business_product_id', $oferta->id)->first();

    expect((float) $historial->old_price)->toBe(1000.0)->and((float) $historial->new_price)->toBe(1200.0);
});

it('el precio de la libra vuelve exacto: cuatro decimales por gramo, dos en la API', function () {
    $negocio = Tiendas::crear();
    $oferta = Surtido::oferta($negocio, 9002, 2, ['sale_unit' => 'libra']);
    $oferta->fill(app(CatalogoDeProductos::class)->columnasDeLaOferta($oferta, 9003, []))->save();

    $historial = DB::table('product_price_history')->where('business_product_id', $oferta->id)->first();
    $panel = DB::table('business_products')->where('id', $oferta->id)->value('price');

    expect((string) $panel)->toBe('18.0060')
        ->and(ProductBusiness::find($oferta->id)->price)->toBe('9003.00')
        ->and((float) $historial->old_price)->toBe(18.004)->and((float) $historial->new_price)->toBe(18.006)
        ->and(collect((new ProductosDelPanel)->listado(negocio: (int) $negocio->id)->get())
            ->firstWhere('busines_products_id', $oferta->id)->price)->toBe('9003.00');
});
