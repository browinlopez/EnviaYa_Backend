<?php

use App\Models\Marketing\Coupon;
use App\Models\Order\OrdersSales;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

// Bold se llama con el pedido ya guardado; si falla, el pedido se suelta como antes.

/** @return array<string, mixed> */
function tiendaParaCobrarFueraDeLaTransaccion(): array
{
    config([
        'services.bold.base_url' => 'https://api.bold.test',
        'services.bold.api_key' => 'clave-de-prueba',
    ]);

    Rol::firstOrCreate(['rol_id' => 1], ['name' => 'comprador', 'guard_name' => 'web']);
    $comprador = User::factory()->create(['rol' => 1]);
    DB::table('buyer')->insert([
        'user_id' => $comprador->user_id, 'qualification' => 0, 'belongs_to_complex' => 0, 'state' => 1,
    ]);

    $tipo = DB::table('category_business')->insertGetId(['name' => 'Tienda'], 'id');
    $negocio = DB::table('business')->insertGetId([
        'name' => 'Tienda del cobro', 'qualification' => 0, 'state' => 1, 'type' => $tipo,
        'latitude' => 11.0, 'longitude' => -74.8,
    ], 'busines_id');
    $producto = DB::table('products')->insertGetId(['name' => 'Arroz', 'state' => 1], 'products_id');
    DB::table('products_business')->insert([
        'busines_id' => $negocio, 'products_id' => $producto, 'price' => 3000, 'amount' => 10,
    ]);
    $direccion = DB::table('user_address')->insertGetId([
        'user_id' => $comprador->user_id, 'address' => 'Calle 1',
        'latitude' => 11.001, 'longitude' => -74.801, 'state' => 1,
    ], 'address_id');
    DB::table('payment_methods')->insertOrIgnore([
        ['methods_id' => 1, 'name' => 'Efectivo', 'state' => 1],
        ['methods_id' => 2, 'name' => 'Tarjeta', 'state' => 1],
    ]);

    Sanctum::actingAs($comprador);

    return compact('comprador', 'negocio', 'producto', 'direccion');
}

/** @return array<string, mixed> */
function cuerpoDelCobroConTarjeta(array $t, array $extra = []): array
{
    return [
        'user_id' => $t['comprador']->user_id,
        'busines_id' => $t['negocio'],
        'address_id' => $t['direccion'],
        'products' => [['product_id' => $t['producto'], 'amount' => 2]],
        'methods_id' => 2,
        'payment_method' => ['type' => 'CARD'],
    ] + $extra;
}

function arrozQueQueda(array $t): int
{
    return (int) DB::table('products_business')
        ->where('busines_id', $t['negocio'])->where('products_id', $t['producto'])->value('amount');
}

it('a Bold se le llama con el pedido ya guardado y fuera de la transacción', function () {
    $t = tiendaParaCobrarFueraDeLaTransaccion();
    // RefreshDatabase envuelve la prueba en su propia transacción: ese es el nivel «sin abrir».
    $base = DB::transactionLevel();
    $vistos = [];

    Http::fake(function (PeticionHttp $peticion) use (&$vistos) {
        $vistos[] = [
            'nivel' => DB::transactionLevel(),
            'pedido' => OrdersSales::where('payment_state', OrdersSales::ESPERANDO_PAGO)->exists(),
            'arroz_apartado' => (int) DB::table('products_business')->value('amount'),
        ];

        return str_ends_with($peticion->url(), '/v1/payment-intent')
            ? Http::response(['payload' => ['status' => 'ACTIVE']], 201)
            : Http::response(['payload' => [
                'transaction_id' => 'TX-1',
                'status' => 'PROCESSING',
                'next_actions' => ['qr_payload' => 'iVBORw0KGgo'],
            ]], 201);
    });

    $this->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t))
        ->assertCreated()
        ->assertJsonPath('action.qr_payload', 'iVBORw0KGgo');

    expect($vistos)->toHaveCount(2)
        ->and(collect($vistos)->pluck('nivel')->unique()->all())->toBe([$base])
        ->and(collect($vistos)->pluck('pedido')->unique()->all())->toBe([true])
        ->and($vistos[0]['arroz_apartado'])->toBe(8);
});

it('si Bold falla, el pedido se suelta: existencias y cupón vuelven y no aparece', function () {
    $t = tiendaParaCobrarFueraDeLaTransaccion();
    Coupon::create([
        'code' => 'MITAD', 'type' => 'percent', 'value' => 50, 'max_uses' => 5,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addDay()->toDateString(),
    ]);

    Http::fake([
        '*/v1/payment-intent' => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
        '*/v1/payment' => Http::response(['errors' => [['code' => 'X']]], 500),
    ]);

    $this->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t, ['coupon_code' => 'MITAD']))
        ->assertStatus(422);

    $pedido = OrdersSales::latest('orderSales_id')->first();

    expect(arrozQueQueda($t))->toBe(10)
        ->and((int) DB::table('coupons')->where('code', 'MITAD')->value('uses_count'))->toBe(0)
        ->and($pedido->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and((bool) $pedido->stock_descontado)->toBeFalse()
        ->and(OrdersSales::confirmados()->count())->toBe(0);
});

it('el reintento tras un fallo de Bold reutiliza el pedido y vuelve a apartar', function () {
    $t = tiendaParaCobrarFueraDeLaTransaccion();

    Http::fake([
        '*/v1/payment-intent' => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
        '*/v1/payment' => Http::sequence()
            ->push(['errors' => [['code' => 'X']]], 500)
            ->push(['payload' => ['transaction_id' => 'TX-2', 'status' => 'PROCESSING',
                'next_actions' => ['qr_payload' => 'QR']]], 201),
    ]);

    $this->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t))->assertStatus(422);
    $this->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t))->assertCreated();

    expect(OrdersSales::count())->toBe(1)
        ->and(OrdersSales::first()->payment_state)->toBe(OrdersSales::ESPERANDO_PAGO)
        ->and(arrozQueQueda($t))->toBe(8);
});

it('repetir la misma petición con la misma Idempotency-Key devuelve el mismo pedido', function () {
    $t = tiendaParaCobrarFueraDeLaTransaccion();

    Http::fake([
        '*/v1/payment-intent' => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
        '*/v1/payment' => Http::response(['payload' => [
            'transaction_id' => 'TX-3', 'status' => 'PROCESSING', 'next_actions' => ['qr_payload' => 'QR'],
        ]], 201),
    ]);

    $clave = (string) Str::uuid();
    $primera = $this->withHeader('Idempotency-Key', $clave)
        ->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t))->assertCreated();
    $segunda = $this->withHeader('Idempotency-Key', $clave)
        ->postJson('/v1/orders/orders', cuerpoDelCobroConTarjeta($t))->assertCreated()
        ->assertHeader('Idempotent-Replayed', 'true');

    expect($segunda->json())->toBe($primera->json())
        ->and(OrdersSales::count())->toBe(1);

    // Bold se llamó una sola vez: intent y pago de la primera.
    Http::assertSentCount(2);
});
