<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\TarifaPorDistancia;
use App\Support\Pesos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Ventas\Pedidos;

// Decisión del dueño (2026-12-23): lo que paga el cliente va al 100; la comisión sigue exacta.
beforeEach(fn () => Ajustes::olvidar());

function redondeoPromo(Pedidos $e, array $datos): void
{
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/promociones', $datos + ['hasta' => 'semana'])->assertCreated();
}

function redondeoVenta(int $id): object
{
    return DB::table('sales')->where('id', $id)->first();
}

it('Pesos::alCien lleva al 100 más cercano y la mitad sube', function () {
    expect(Pesos::alCien(1190))->toBe(1200)
        ->and(Pesos::alCien(1140))->toBe(1100)
        ->and(Pesos::alCien(3960))->toBe(4000)
        ->and(Pesos::alCien(1150))->toBe(1200)
        ->and(Pesos::alCien(2437))->toBe(2400)
        ->and(Pesos::alCien(1400 * 0.85))->toBe(1200)
        ->and(Pesos::alCien(1149.9999999999998))->toBe(1200)
        ->and(Pesos::alCien(0))->toBe(0)
        ->and(Pesos::linea(1190, 3))->toBe(3600)
        ->and(Pesos::rebaja(10500, 5250))->toBe(5200)
        ->and(Pesos::rebaja(10000, 1500))->toBe(1500)
        ->and(Pesos::rebaja(3000, 9000))->toBe(3000);
});

it('la promoción deja el precio en $1.200 y la comisión va sobre lo cobrado a la tienda', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    $gaseosa = Surtido::oferta($e->negocio, 1400, 10);
    $galletas = Surtido::oferta($e->negocio, 1190, 10);
    redondeoPromo($e, ['texto' => '15% en la gaseosa', 'productos' => [$gaseosa->product_id], 'tipo' => 'porcentaje', 'porcentaje' => 15]);

    $id = (int) $e->pedir([Pedidos::unidades($gaseosa->product_id, 2), Pedidos::unidades($galletas->product_id, 3)])
        ->assertCreated()->json('order.order_id');
    $v = redondeoVenta($id);

    // 1.400 al 15 % = 1.190 → 1.200 (−200 c/u); las galletas de 1.190 se cobran a 1.200.
    expect((float) $v->subtotal)->toBe(6400.0)
        ->and((float) $v->discount)->toBe(400.0)
        ->and(fmod((float) $v->total, 100.0))->toBe(0.0)
        ->and((float) $v->total)->toBe(6000.0 + (float) $v->delivery_fee)
        ->and(DB::table('sale_items')->where('sale_id', $id)->pluck('line_total')->map(fn ($t) => (float) $t)->sort()->values()->all())
        ->toBe([2800.0, 3600.0])
        ->and((float) $v->platform_fee)->toBe(round(6000 * 0.03, 2));
});

it('el bono de bienvenida deja redondos lo descontado y lo pagado', function () {
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => true, 'operacion.bono_bienvenida_porcentaje' => 0.2,
        'operacion.bono_bienvenida_tope' => 4000], null);
    $e = Pedidos::armar();
    $leche = Surtido::oferta($e->negocio, 4100, 10);

    $id = (int) $e->pedir([Pedidos::unidades($leche->product_id, 3)])->assertCreated()->json('order.order_id');
    $v = redondeoVenta($id);

    // 20 % de 12.300 = 2.460: se pagan 9.840 → 9.800 y el bono es la resta.
    expect((float) $v->discount)->toBe(2500.0)
        ->and((float) DB::table('sale_discounts')->where('sale_id', $id)->where('type', 'welcome')->value('amount'))->toBe(2500.0)
        ->and((float) $v->total)->toBe(9800.0);
});

it('la línea al peso se cobra al 100 y el pesaje no la mueve', function () {
    $e = Pedidos::armar();
    $queso = Surtido::oferta($e->negocio, 9025, 6, ['sale_unit' => 'libra']);

    $id = (int) $e->pedir([['product_id' => $queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 0.27]])
        ->assertCreated()->json('order.order_id');
    $linea = DB::table('sale_items')->where('sale_id', $id)->first();

    // 9.025 × 0,27 = 2.436,75 → 2.400.
    expect((float) $linea->line_total)->toBe(2400.0)->and((float) redondeoVenta($id)->subtotal)->toBe(2400.0);

    $e->mover($e->dueno, $id, 2)->assertOk();
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => 0.28]]])
        ->assertOk();

    expect((float) DB::table('sale_items')->where('id', $linea->id)->value('line_total'))->toBe(2400.0)
        ->and((float) redondeoVenta($id)->subtotal)->toBe(2400.0);
});

it('lo pedido por valor va al 100: «$2.437 de queso» se cobra $2.400', function () {
    $e = Pedidos::armar();
    DB::table($e->queso->getTable())->where('id', $e->queso->id)->update(['allows_value_based_sale' => true]);

    $e->pedir([['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => 2437]])
        ->assertCreated()->assertJsonPath('order.details.0.line_total', '2400.00');
});

it('la tarjeta de la preorden cotiza al 100 y se cobra lo mismo', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    // El tendero pone $1.190 a mano: el arroz de lista vale 3.500, así que no lleva promoción.
    $tarjeta = ['type' => 'preorder', 'preorder_id' => 1733100000123, 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'quantity' => 3, 'price' => 1190]], 'total' => 3570];
    $mensaje = (int) $this->postJson('/v1/chats/send-message', [
        'user_id' => $e->dueno->getKey(), 'recipient_id' => $e->vecino->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'status' => 'confirmed']])
        ->assertOk();
    $cuenta = json_decode((string) DB::table('messages')->where('id', $mensaje)->value('content'), true)['cuenta'];

    expect($cuenta)->toMatchArray(['subtotal' => 3600, 'total_productos' => 3600]);

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)],
        ['preorder_message_id' => $mensaje, 'expected_total' => $cuenta['total']])->assertCreated()->json('order.order_id');

    expect((float) redondeoVenta($id)->total)->toBe((float) $cuenta['total'])
        ->and((float) redondeoVenta($id)->subtotal)->toBe(3600.0);
});

it('el Mostrador cotiza y cobra al 100', function () {
    $e = Pedidos::armar();
    $galletas = Surtido::oferta($e->negocio, 1190, 10);
    Sanctum::actingAs($e->dueno);
    $lineas = [['products_id' => $galletas->product_id, 'amount' => 3]];

    $this->postJson('/v1/negocio/ventas-mostrador/cotizar', ['lineas' => $lineas])
        ->assertOk()->assertJsonPath('data.subtotal', 3600)->assertJsonPath('data.total', 3600);

    $r = $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => $lineas, 'forma_de_pago' => 'efectivo', 'cash_tendered' => 5000],
        ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect($r->json('data.total'))->toEqual(3600)->and($r->json('data.change_given'))->toEqual(1400)
        ->and((float) DB::table('payments')->where('sale_id', $r->json('data.venta_id'))->value('amount'))->toBe(3600.0);
});

it('en el Mostrador el precio puesto a mano también se cobra al 100, sin comisión aparte', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);

    // 2.370 a mano → 2.400 por unidad: dos son 4.800.
    $r = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2, 'price' => 2370]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $v = redondeoVenta((int) $r->json('data.venta_id'));

    // En efectivo el Mostrador no lleva comisión de VeciPa'Ya: queda en cero, sobre lo cobrado redondo.
    expect((float) $v->total)->toBe(4800.0)
        ->and((float) DB::table('sale_items')->where('sale_id', $v->id)->value('line_total'))->toBe(4800.0)
        ->and((float) $v->platform_fee)->toBe(0.0);
});

it('una tarifa de domicilio que no es redonda se cobra al 100', function () {
    Ajustes::guardar(['operacion.tarifa_domicilio' => 2050, 'operacion.paso_precio' => 1020], null);
    $tarifas = app(TarifaPorDistancia::class);

    expect($tarifas->paraDistancia(null))->toBe(2100.0)
        ->and($tarifas->paraDistancia(0.4))->toBe(2100.0)
        ->and($tarifas->paraDistancia(1.51))->toBe(3100.0);
});
