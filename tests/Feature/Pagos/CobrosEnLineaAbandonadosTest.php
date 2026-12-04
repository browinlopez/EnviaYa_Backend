<?php

use App\Models\Marketing\Coupon;
use App\Models\Order\OrdersSales;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

// Un pedido con QR, PSE o tarjeta que nadie pagó no se queda con el inventario ni el cupón.

/** @return array<string, mixed> */
function tiendaConCobroAbandonado(): array
{
    config(['services.bold.base_url' => 'https://api.bold.test', 'services.bold.api_key' => 'clave-de-prueba']);
    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);
    $comprador = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert(['user_id' => $comprador->user_id, 'qualification' => 0, 'belongs_to_complex' => 0, 'state' => 1]);
    $tipo = DB::table('category_business')->insertGetId(['name' => 'Tienda'], 'id');
    $negocio = DB::table('business')->insertGetId([
        'name' => 'Tienda', 'qualification' => 0, 'state' => 1, 'type' => $tipo, 'latitude' => 11.0, 'longitude' => -74.8,
    ], 'busines_id');
    $producto = DB::table('products')->insertGetId(['name' => 'Arroz', 'state' => 1], 'products_id');
    DB::table('products_business')->insert(['busines_id' => $negocio, 'products_id' => $producto, 'price' => 3000, 'amount' => 10]);
    $direccion = DB::table('user_address')->insertGetId([
        'user_id' => $comprador->user_id, 'address' => 'Calle 1', 'latitude' => 11.001, 'longitude' => -74.801, 'state' => 1,
    ], 'address_id');
    DB::table('payment_methods')->insertOrIgnore([['methods_id' => 2, 'name' => 'Tarjeta', 'state' => 1]]);
    Coupon::create([
        'code' => 'MITAD', 'type' => 'percent', 'value' => 50, 'max_uses' => 5,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addDay()->toDateString(),
    ]);

    return compact('comprador', 'negocio', 'producto', 'direccion');
}

/** Bold abre el cobro y, cuando se le pregunta después, contesta lo que diga `$estado`. */
function boldQueContesta(array &$estado): void
{
    Http::fake(function (PeticionHttp $p) use (&$estado) {
        if ($p->method() === 'GET') {
            return Http::response(...$estado);
        }

        return str_ends_with($p->url(), '/v1/payment-intent')
            ? Http::response(['payload' => ['status' => 'ACTIVE']], 201)
            : Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING',
                'next_actions' => ['qr_payload' => 'iVBORw0KGgo']]], 201);
    });
}

function pedidoSinPagar(array $t): OrdersSales
{
    Sanctum::actingAs($t['comprador']);
    test()->postJson('/v1/orders/orders', [
        'user_id' => $t['comprador']->user_id, 'busines_id' => $t['negocio'], 'address_id' => $t['direccion'],
        'products' => [['product_id' => $t['producto'], 'amount' => 2]], 'methods_id' => 2,
        'payment_method' => ['type' => 'CARD'], 'coupon_code' => 'MITAD',
    ])->assertCreated();

    return OrdersSales::latest('orderSales_id')->firstOrFail();
}

function arrozQueTiene(array $t): int
{
    return (int) DB::table('products_business')->where('products_id', $t['producto'])->value('amount');
}

function usosDelCupon(): int
{
    return (int) DB::table('coupons')->where('code', 'MITAD')->value('uses_count');
}

test('pasada la hora sin pagar se suelta como un rechazo: inventario, cupón y sin aparecer', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);
    expect(arrozQueTiene($t))->toBe(8)->and(usosDelCupon())->toBe(1);

    $this->travel(61)->minutes();
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    $pedido->refresh();
    expect(arrozQueTiene($t))->toBe(10)
        ->and(usosDelCupon())->toBe(0)
        ->and($pedido->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and((int) $pedido->state)->not->toBe(OrdersSales::CANCELADO)
        ->and(OrdersSales::confirmados()->count())->toBe(0);
});

test('si Bold sí cobró, el pedido se confirma por el camino de siempre', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);

    $this->travel(61)->minutes();
    $estado = [['payload' => ['status' => 'APPROVED', 'transaction_id' => 'TX-1']]];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect($pedido->refresh()->payment_state)->toBe('paid')
        ->and(arrozQueTiene($t))->toBe(8)
        ->and(usosDelCupon())->toBe(1)
        ->and(OrdersSales::confirmados()->count())->toBe(1)
        ->and(DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('status'))->toBe('approved');
});

test('si Bold no contesta, se reintenta en la siguiente vuelta', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);

    $this->travel(61)->minutes();
    $estado = [['errors' => [['code' => 'X']]], 503];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::ESPERANDO_PAGO)->and(arrozQueTiene($t))->toBe(8);

    $estado = [['payload' => ['status' => 'REJECTED']]];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)->and(arrozQueTiene($t))->toBe(10);
});

test('una referencia que Bold no conoce también se suelta', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);

    $this->travel(61)->minutes();
    $estado = [['errors' => ['Reference not found']], 404];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)->and(arrozQueTiene($t))->toBe(10);
});

test('un cobro de hace menos de una hora no se toca ni se le pregunta a Bold', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);

    $this->travel(30)->minutes();
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    Http::assertSentCount(2);
    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::ESPERANDO_PAGO)->and(arrozQueTiene($t))->toBe(8);
});

test('el rechazo que llega al consultar el pago también suelta lo apartado', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);
    $referencia = DB::table('payment_intents')->where('orderSales_id', $pedido->orderSales_id)->value('bold_reference_id');

    $estado = [['payload' => ['status' => 'REJECTED', 'transaction_id' => 'TX-1']]];
    $this->getJson("/v1/bold/status/{$referencia}")->assertOk();

    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and(arrozQueTiene($t))->toBe(10)
        ->and(usosDelCupon())->toBe(0);
});

test('el rechazo que avisa Bold por el webhook también suelta lo apartado', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $pedido = pedidoSinPagar($t);
    config(['services.bold.webhook_secret' => 'secreto-de-prueba']);
    $cuerpo = json_encode(['id' => 'notif-1', 'type' => 'SALE_REJECTED', 'subject' => 'TX-1', 'data' => []]);

    $this->call('POST', '/v1/webhooks/bold', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), 'secreto-de-prueba'),
    ], $cuerpo)->assertOk();

    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and(arrozQueTiene($t))->toBe(10)
        ->and(usosDelCupon())->toBe(0);
});

/** Una venta de mostrador con QR esperando el pago, con 2 de 10 unidades apartadas. */
function qrDelMostradorEsperando(array $t): int
{
    DB::table('products_business')->where('products_id', $t['producto'])->update(['amount' => 8]);
    $venta = DB::table('ventas_mostrador')->insertGetId([
        'busines_id' => $t['negocio'], 'total' => 6000, 'forma_de_pago' => 'qr', 'estado_pago' => 'esperando',
        'bold_referencia' => 'MOS-1', 'vendida_at' => now(), 'created_at' => now(), 'updated_at' => now(),
    ], 'venta_id');
    DB::table('ventas_mostrador_lineas')->insert([
        'venta_id' => $venta, 'products_id' => $t['producto'], 'nombre' => 'Arroz', 'cantidad' => 2,
        'unit_price' => 3000, 'line_total' => 6000,
    ]);

    return $venta;
}

test('el QR del mostrador que nadie pagó se rechaza y devuelve el inventario', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'PROCESSING']]];
    boldQueContesta($estado);
    $venta = qrDelMostradorEsperando($t);

    $this->travel(61)->minutes();
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('ventas_mostrador')->where('venta_id', $venta)->value('estado_pago'))->toBe('rechazada')
        ->and(arrozQueTiene($t))->toBe(10);
});

test('el QR del mostrador que sí se pagó queda pagado', function () {
    $t = tiendaConCobroAbandonado();
    $estado = [['payload' => ['status' => 'APPROVED']]];
    boldQueContesta($estado);
    $venta = qrDelMostradorEsperando($t);

    $this->travel(61)->minutes();
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(DB::table('ventas_mostrador')->where('venta_id', $venta)->value('estado_pago'))->toBe('pagada')
        ->and(arrozQueTiene($t))->toBe(8);
});

test('el programador lo corre cada cinco minutos sin solaparse', function () {
    $evento = collect(app(Schedule::class)->events())
        ->first(fn ($e) => str_contains((string) $e->command, 'pagos:vencer-cobros'));

    expect($evento)->not->toBeNull()
        ->and($evento->expression)->toBe('*/5 * * * *')
        ->and($evento->withoutOverlapping)->toBeTrue();
});
