<?php

use App\Models\Area;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

// «Cobros sin pedido»: lo cobrado sobre un pedido soltado se devuelve, se asigna o se descarta.

/** @return array<string, mixed> */
function escenarioSinPedido(): array
{
    config(['services.bold.base_url' => 'https://api.bold.test', 'services.bold.api_key' => 'clave-de-prueba',
        'services.bold.webhook_secret' => 'secreto-de-prueba']);
    $GLOBALS['boldSinPedido'] = ['falla' => false, 'estado' => 'PROCESSING'];
    Http::fake(function (PeticionHttp $p) {
        $b = $GLOBALS['boldSinPedido'];

        return match (true) {
            $p->method() === 'GET' => Http::response(['payload' => ['status' => $b['estado']]]),
            str_ends_with($p->url(), '/v1/payment-intent') => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
            str_ends_with($p->url(), '/v1/payment/void') => $b['falla'] ? Http::response([], 500)
                : Http::response(['payload' => ['status' => 'VOIDED']]),
            str_ends_with($p->url(), '/v1/payment/refund') => Http::response(['payload' => ['status' => 'PROCESSING']]),
            default => Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING']], 201),
        };
    });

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

    return compact('comprador', 'negocio', 'producto', 'direccion');
}

// Pide con tarjeta, Bold lo vence y después avisa que sí cobró: queda un cobro sin pedido.
function cobroSinPedido(array $t): OrdersSales
{
    Sanctum::actingAs($t['comprador']);
    test()->postJson('/v1/orders/orders', [
        'user_id' => $t['comprador']->user_id, 'busines_id' => $t['negocio'], 'address_id' => $t['direccion'],
        'products' => [['product_id' => $t['producto'], 'amount' => 2]], 'methods_id' => 2,
        'payment_method' => ['type' => 'CARD'],
    ])->assertCreated();
    $pedido = OrdersSales::latest('orderSales_id')->firstOrFail();

    test()->travel(61)->minutes();
    $GLOBALS['boldSinPedido']['estado'] = 'EXPIRED';
    test()->artisan('pagos:vencer-cobros')->assertSuccessful();

    $cuerpo = json_encode(['id' => 'notif-tarde', 'type' => 'SALE_APPROVED', 'subject' => 'TX-1', 'data' => []]);
    test()->call('POST', '/v1/webhooks/bold', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), 'secreto-de-prueba'),
    ], $cuerpo)->assertOk();
    $GLOBALS['boldSinPedido']['estado'] = 'APPROVED';

    return $pedido->refresh();
}

function gestorDePagos(string $nivel = 'gestor'): User
{
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    $u = User::factory()->create(['rol' => 4, 'area_id' => Area::where('code', 'sistema')->firstOrFail()->id, 'access_level' => $nivel]);
    Sanctum::actingAs($u);

    return $u;
}

function pendientesSinPedido(): array
{
    return collect(test()->getJson('/v1/admin/payments?status_group=sin_capturar')->assertOk()->json('data'))
        ->pluck('payments_id')->all();
}

function stockDeArroz(array $t): int
{
    return (int) DB::table('products_business')->where('products_id', $t['producto'])->value('amount');
}

beforeEach(fn () => $this->travelTo(now()->setTime(9, 0)));

test('descartar pide nota, queda auditado y sale de la lista de pendientes', function () {
    $t = escenarioSinPedido();
    $pago = DB::table('payments')->where('orderSales_id', cobroSinPedido($t)->orderSales_id)->value('payments_id');
    $yo = gestorDePagos();
    config(['audit.console' => true]);
    expect(pendientesSinPedido())->toBe([$pago]);

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", [])->assertStatus(422);
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])
        ->assertOk()->assertJsonPath('resolucion', 'descartado');

    expect(pendientesSinPedido())->toBe([]);
    $fila = collect($this->getJson('/v1/admin/payments?status_group=sin_capturar_resueltos')->json('data'))->sole();
    expect($fila)->toMatchArray([
        'captura_resolucion' => 'descartado', 'captura_nota' => 'devuelto por fuera', 'captura_resuelta_por' => $yo->name,
    ])->and($fila['captura_resuelta_at'])->not->toBeNull();
    expect(DB::table('audits')->where('auditable_type', Payment::class)
        ->where('auditable_id', $pago)->where('user_id', $yo->user_id)->exists())->toBeTrue();
});

test('devolver anula en Bold una sola vez aunque se toque dos veces', function () {
    $t = escenarioSinPedido();
    $pago = DB::table('payments')->where('orderSales_id', cobroSinPedido($t)->orderSales_id)->value('payments_id');
    $this->travelTo(now()->setTime(10, 0));
    gestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertOk()
        ->assertJsonPath('resolucion', 'devuelto')->assertJsonPath('refund_status', 'anulada');
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertOk()->assertJsonPath('refund_status', 'anulada');

    expect(Http::recorded(fn (PeticionHttp $p) => str_ends_with($p->url(), '/v1/payment/void'))->count())->toBe(1)
        ->and(DB::table('payments')->where('payments_id', $pago)->value('refund_status'))->toBe('anulada')
        ->and(pendientesSinPedido())->toBe([]);
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'otra cosa'])->assertStatus(409);
});

test('si Bold no contesta la devolución, el cobro sigue pendiente', function () {
    $t = escenarioSinPedido();
    $pago = DB::table('payments')->where('orderSales_id', cobroSinPedido($t)->orderSales_id)->value('payments_id');
    gestorDePagos();
    $GLOBALS['boldSinPedido']['falla'] = true;

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertStatus(409);

    expect(pendientesSinPedido())->toBe([$pago]);
});

test('asignar revive el pedido del mismo comprador, tienda y monto', function () {
    $t = escenarioSinPedido();
    $pedido = cobroSinPedido($t);
    $pago = DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('payments_id');
    expect(stockDeArroz($t))->toBe(10);
    gestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar", ['nota' => 'llegó tarde'])->assertOk()
        ->assertJsonPath('resolucion', 'asignado')->assertJsonPath('order_id', $pedido->orderSales_id);

    expect($pedido->refresh()->payment_state)->toBe('paid')
        ->and(OrdersSales::confirmados()->count())->toBe(1)
        ->and(stockDeArroz($t))->toBe(8)
        ->and(pendientesSinPedido())->toBe([]);
});

test('no se asigna a un pedido de otro comprador ni a uno cancelado', function () {
    $t = escenarioSinPedido();
    $pedido = cobroSinPedido($t);
    $pago = DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('payments_id');
    $otro = $pedido->replicate();
    $vecino = User::factory()->create(['rol' => 1]);
    $otro->buyer_id = DB::table('buyer')->insertGetId(
        ['user_id' => $vecino->user_id, 'qualification' => 0, 'belongs_to_complex' => 0, 'state' => 1], 'buyer_id');
    $otro->save();
    gestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar", ['order_id' => $otro->orderSales_id])
        ->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'otro comprador'));

    $pedido->forceFill(['state' => OrdersSales::CANCELADO])->save();
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar")
        ->assertStatus(409)->assertJsonPath('message', fn ($m) => str_contains($m, 'cancelado'));

    expect(pendientesSinPedido())->toBe([$pago]);
});

test('solo quien gestiona pagos resuelve un cobro sin pedido', function () {
    $t = escenarioSinPedido();
    $pago = DB::table('payments')->where('orderSales_id', cobroSinPedido($t)->orderSales_id)->value('payments_id');
    gestorDePagos('consulta');

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])->assertForbidden();
    expect(pendientesSinPedido())->toBe([$pago]);
});

test('un pago normal no se puede resolver como cobro sin pedido', function () {
    $t = escenarioSinPedido();
    $pedido = cobroSinPedido($t);
    $pago = DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('payments_id');
    DB::table('orderssales')->where('orderSales_id', $pedido->orderSales_id)->update(['payment_state' => 'paid']);
    gestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])->assertStatus(409);
    $this->postJson('/v1/admin/payments/999999/sin-capturar/descartar', ['nota' => 'devuelto por fuera'])->assertNotFound();
});
