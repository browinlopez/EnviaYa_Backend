<?php

declare(strict_types=1);

use App\Services\PulsoDelConjunto;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('lo más vendido cuenta lo entregado de la tienda de la sesión, sin el mostrador ni el cancelado', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e, null, 2);
    Flota::entregar($e, $id, $e->domi);
    $cancelado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 4)])->assertCreated()->json('order.order_id');
    Sanctum::actingAs($e->vecino);
    $this->putJson("/v1/orders/{$cancelado}/cancel")->assertOk();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 3]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    $r = $this->getJson('/v1/negocio/mas-vendidos')->assertOk();

    expect(array_keys($r->json()))->toBe(['dias', 'desde', 'hasta', 'productos'])
        ->and($r->json('productos'))->toEqual([[
            'product_id' => $e->arroz->product_id, 'nombre' => DB::table('products')->where('id', $e->arroz->product_id)->value('name'),
            'imagen' => DB::table('products')->where('id', $e->arroz->product_id)->value('image'),
            'precio' => 3500.0, 'unidades' => 2.0, 'facturado' => 7000.0, 'pedidos' => 1, 'sale_unit' => 'unidad',
        ]]);

    // Otra tienda con su dueño no ve nada de la primera.
    [$otro] = Tiendas::conDueno();
    Sanctum::actingAs($otro);
    $this->getJson('/v1/negocio/mas-vendidos')->assertOk()->assertJsonPath('productos', []);
});

it('lo pesado por libra vuelve a libras y su precio de hoy también', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    Sanctum::actingAs($e->dueno);
    $linea = (int) DB::table('sale_items')->where('sale_id', $id)->value('id');
    $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea, 'qty_final' => 1.6]]])
        ->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $id, $e->domi);

    Sanctum::actingAs($e->dueno);
    $fila = $this->getJson('/v1/negocio/mas-vendidos')->assertOk()->json('productos.0');

    expect($fila)->toMatchArray(['product_id' => $e->queso->product_id, 'precio' => 9000.0, 'unidades' => 1.6,
        'facturado' => 13500.0, 'pedidos' => 1, 'sale_unit' => 'libra']);
});

it('con orden=facturado elige por la plata que dejó y no por las unidades', function () {
    $e = Pedidos::armar();
    $arroz = Flota::despachado($e, null, 3);
    Flota::entregar($e, $arroz, $e->domi);
    $id = (int) $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 1.5]])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    Sanctum::actingAs($e->dueno);
    $linea = (int) DB::table('sale_items')->where('sale_id', $id)->value('id');
    $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea, 'qty_final' => 1.5]]])
        ->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Flota::entregar($e, $id, $e->domi);
    Sanctum::actingAs($e->dueno);

    // 3 arroces ($10.500) mueven más unidades; 1,5 lb de queso deja más plata.
    expect($this->getJson('/v1/negocio/mas-vendidos?limite=1')->assertOk()->json('productos.0.product_id'))
        ->toBe($e->arroz->product_id)
        ->and($this->getJson('/v1/negocio/mas-vendidos?limite=1&orden=facturado')->assertOk()->json('productos.0.product_id'))
        ->toBe($e->queso->product_id);
    $this->getJson('/v1/negocio/mas-vendidos?orden=otro')->assertUnprocessable();
});

it('el pulso del conjunto lee los pedidos de sus residentes sobre la V3', function () {
    $e = Pedidos::armar();
    $c = Conjunto::armar();
    $e->direccion = $c->direccion($e->vecino, '2', '201');
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    $pulso = app(PulsoDelConjunto::class);
    $hoy = CarbonImmutable::now();
    $reporte = $pulso->reporte($c->id, $hoy->subDay(), $hoy->addDay());
    $resumen = $pulso->resumen($c->id, $hoy->subDay(), $hoy->addDay());

    expect($reporte['totales'])->toMatchArray(['pedidos' => 1, 'entregados' => 1, 'cancelados' => 0])
        ->and((float) $reporte['totales']['valor_pedidos'])->toEqual((float) DB::table('sales')->where('id', $id)->value('total'))
        ->and($resumen)->toHaveKeys(['hoy', 'comparativa', 'series', 'por_hora', 'torres', 'identificacion'])
        ->and($pulso->porCelador($c->id, $hoy->subDay(), $hoy->addDay()))->toBeArray()
        ->and($pulso->historialEnElConjunto($c->id, Flota::domiId($e->domi)))->toBeArray();
});
