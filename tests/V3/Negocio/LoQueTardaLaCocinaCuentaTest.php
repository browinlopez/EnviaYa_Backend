<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\PlazoPorDistancia;
use Illuminate\Support\Facades\DB;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Prometer menos de lo que tarda la cocina es llegar tarde siempre: el plazo toma la mayor.
function plazoCon(?float $km, int $cocina = 0): int
{
    return app(PlazoPorDistancia::class)->minutosPara($km, $cocina);
}

beforeEach(function () {
    Ajustes::guardar([
        'operacion.tiempo_entrega_min' => 20,
        'operacion.minutos_por_km' => 4,
        'operacion.tiempo_entrega_max' => 90,
    ], null);
});

it('una cocina lenta levanta el plazo por encima de la base', function () {
    $sinCocina = plazoCon(0.5);
    $conSancocho = plazoCon(0.5, 35);

    expect($conSancocho)->toBeGreaterThan($sinCocina);
    expect($conSancocho)->toBeGreaterThanOrEqual(35);
});

it('la cocina NO se suma a la base: se queda con la mayor', function () {
    expect(plazoCon(null, 30))->toBe(30);
    expect(plazoCon(null, 30))->not->toBe(50);
});

it('una cocina rápida NO baja el plazo por debajo de la base', function () {
    expect(plazoCon(null, 0))->toBe(20);
    expect(plazoCon(null, 3))->toBe(20);
});

it('la cocina y la distancia se SUMAN entre ellas', function () {
    $cerca = plazoCon(1.0, 40);
    $lejos = plazoCon(5.0, 40);

    expect($lejos)->toBeGreaterThan($cerca);
    expect($cerca)->toBeGreaterThanOrEqual(40);
});

it('el tope no puede prometer menos de lo que tarda la cocina', function () {
    Ajustes::guardar(['operacion.tiempo_entrega_max' => 30], null);

    expect(plazoCon(8.0, 60))->toBeGreaterThanOrEqual(60);
});

it('CONTROL: sin platos que lo declaren, el plazo es el de siempre', function () {
    expect(plazoCon(null))->toBe(20);
    expect(plazoCon(2.0))->toBe(plazoCon(2.0, 0));
    expect(plazoCon(5.0))->toBe(plazoCon(5.0, 0));
});

it('el pedido sabe cuánto tarda su cocina, y es el MÁXIMO de sus platos', function () {
    $e = Pedidos::armar();
    $gaseosa = Surtido::oferta($e->negocio, 2000, 10);
    $sancocho = Surtido::oferta($e->negocio, 15000, 10);

    foreach ([[$gaseosa, 0], [$e->arroz, 18], [$sancocho, 35]] as [$oferta, $minutos]) {
        DB::table('restaurant_products')->insert(['product_id' => $oferta->product_id, 'preparation_minutes' => $minutos]);
    }

    $id = (int) $e->pedir([
        Pedidos::unidades($gaseosa->product_id, 1),
        Pedidos::unidades($e->arroz->product_id, 1),
        Pedidos::unidades($sancocho->product_id, 1),
    ])->assertCreated()->json('order.order_id');

    $modelo = OrdersSales::find($id);

    expect($modelo->minutosDeCocina())->toBe(35);

    expect($modelo->minutosDeCocina())->not->toBe(53);
});
