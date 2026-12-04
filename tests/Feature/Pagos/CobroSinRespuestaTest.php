<?php

use App\Models\Area;
use App\Models\Notification;
use App\Models\Order\OrdersSales;
use App\Models\Rol;
use App\Models\User;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

// Un corte con Bold no es un rechazo: el cobro pudo salir y solo Bold sabe si salió.

/** @return array<string, mixed> */
function tiendaConTarjeta(): array
{
    config(['services.bold.base_url' => 'https://api.bold.test', 'services.bold.api_key' => 'clave-de-prueba',
        'services.bold.webhook_secret' => 'secreto-de-prueba']);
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

/** Bold abre el intento; el cobro contesta `$cobro` y la consulta posterior `$consulta`. */
function boldConCobro(mixed &$cobro, array &$consulta): void
{
    Http::fake(function (PeticionHttp $p) use (&$cobro, &$consulta) {
        if ($p->method() === 'GET') {
            return Http::response(...$consulta);
        }

        return str_ends_with($p->url(), '/v1/payment-intent')
            ? Http::response(['payload' => ['status' => 'ACTIVE']], 201)
            : $cobro;
    });
}

function pagarConTarjeta(array $t)
{
    Sanctum::actingAs($t['comprador']);

    return test()->postJson('/v1/orders/orders', [
        'user_id' => $t['comprador']->user_id, 'busines_id' => $t['negocio'], 'address_id' => $t['direccion'],
        'products' => [['product_id' => $t['producto'], 'amount' => 2]], 'methods_id' => 2,
        'payment_method' => ['type' => 'CARD'],
    ]);
}

function arrozSinApartar(array $t): int
{
    return (int) DB::table('products_business')->where('products_id', $t['producto'])->value('amount');
}

function avisoTardioDeBold(string $tipo, string $transaccion, string $id)
{
    $cuerpo = json_encode(['id' => $id, 'type' => $tipo, 'subject' => $transaccion, 'data' => []]);

    return test()->call('POST', '/v1/webhooks/bold', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), 'secreto-de-prueba'),
    ], $cuerpo);
}

/** @return array<string, mixed>|null la fila del pedido en el panel de pagos */
function filaEnElPanel(int $pedido, string $filtro = ''): ?array
{
    Rol::firstOrCreate(['rol_id' => 4], ['name' => 'admin', 'guard_name' => 'web']);
    Sanctum::actingAs(User::factory()->create([
        'rol' => 4, 'area_id' => Area::where('code', 'sistema')->firstOrFail()->id, 'access_level' => 'gestor',
    ]));

    return collect(test()->getJson('/v1/admin/payments'.$filtro)->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $pedido);
}

test('si el cobro se corta por tiempo, el pedido queda esperando y lo resuelve Bold', function (mixed $corte) {
    $t = tiendaConTarjeta();
    $consulta = [['payload' => ['status' => 'PROCESSING']]];
    boldConCobro($corte, $consulta);

    pagarConTarjeta($t)->assertStatus(503)->assertJsonPath('reason', 'cobro_sin_confirmar');

    $pedido = OrdersSales::latest('orderSales_id')->firstOrFail();
    expect($pedido->payment_state)->toBe(OrdersSales::ESPERANDO_PAGO)
        ->and(arrozSinApartar($t))->toBe(8)
        ->and(OrdersSales::confirmados()->count())->toBe(0);

    // Bold sí había cobrado: el barrido lo confirma y el pedido aparece.
    $this->travel(61)->minutes();
    $consulta = [['payload' => ['status' => 'APPROVED', 'transaction_id' => 'TX-1']]];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect($pedido->refresh()->payment_state)->toBe('paid')->and(arrozSinApartar($t))->toBe(8);
})->with([
    'sin conexión' => [fn () => Http::failedConnection('cURL error 28: timed out')],
    'puerta de enlace caída' => [fn () => Http::response(['errors' => ['timeout']], 504)],
]);

test('si Bold contesta que no, el pedido se suelta como siempre', function () {
    $t = tiendaConTarjeta();
    $cobro = Http::response(['errors' => [['code' => 'X']]], 500);
    $consulta = [['payload' => ['status' => 'PROCESSING']]];
    boldConCobro($cobro, $consulta);

    pagarConTarjeta($t)->assertStatus(422);

    expect(OrdersSales::latest('orderSales_id')->value('payment_state'))->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and(arrozSinApartar($t))->toBe(10);
});

test('lo que Bold cobra después de soltar el pedido no lo revive y sale marcado en el panel', function () {
    $t = tiendaConTarjeta();
    $cobro = Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING']], 201);
    $consulta = [['payload' => ['status' => 'PROCESSING']]];
    boldConCobro($cobro, $consulta);
    pagarConTarjeta($t)->assertCreated();
    $pedido = OrdersSales::latest('orderSales_id')->firstOrFail();

    $this->travel(61)->minutes();
    $consulta = [['payload' => ['status' => 'EXPIRED']]];
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();
    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO);
    expect(filaEnElPanel($pedido->orderSales_id))->toMatchArray(['cobro_sin_capturar' => false]);

    avisoTardioDeBold('SALE_APPROVED', 'TX-1', 'notif-tarde')->assertOk();

    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and(OrdersSales::confirmados()->count())->toBe(0)
        ->and(arrozSinApartar($t))->toBe(10);
    $fila = filaEnElPanel($pedido->orderSales_id);
    expect($fila['cobro_sin_capturar'])->toBeTrue()
        ->and($fila['cobro_sin_capturar_motivo'])->toContain('después de soltar');
    expect(collect(test()->getJson('/v1/admin/payments?status_group=sin_capturar')->assertOk()->json('data'))
        ->pluck('orderSales_id')->all())->toBe([$pedido->orderSales_id]);
});

/** Bold cuyo cobro y consulta cambian a mitad de la prueba. */
function boldQueCambia(array &$bold): void
{
    Http::fake(function (PeticionHttp $p) use (&$bold) {
        $respuesta = match (true) {
            $p->method() === 'GET' => $bold['consulta'],
            str_ends_with($p->url(), '/v1/payment-intent') => Http::response(['payload' => ['status' => 'ACTIVE']], 201),
            default => $bold['cobro'],
        };

        return $respuesta instanceof Closure ? $respuesta($p) : $respuesta;
    });
}

function cobrosMandadosABold(): int
{
    return Http::recorded(fn (PeticionHttp $p) => $p->method() === 'POST' && str_ends_with($p->url(), '/v1/payment'))->count();
}

test('reintentar tras un corte no cobra otra vez mientras Bold no diga qué pasó', function (mixed $consulta) {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => $consulta];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);

    pagarConTarjeta($t)->assertStatus(503)->assertJsonPath('reason', 'cobro_sin_confirmar');

    expect(cobrosMandadosABold())->toBe(1)
        ->and(OrdersSales::count())->toBe(1)
        ->and(OrdersSales::value('payment_state'))->toBe(OrdersSales::ESPERANDO_PAGO);
})->with([
    'Bold no contesta' => [fn () => Http::failedConnection('cURL error 28: timed out')],
    'sigue procesando' => [fn () => Http::response(['payload' => ['status' => 'PROCESSING']])],
]);

test('si el cobro cortado sí salió, el reintento entrega ese pedido sin cobrar de nuevo', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);
    $pedido = OrdersSales::firstOrFail();

    $bold['consulta'] = Http::response(['payload' => ['status' => 'APPROVED', 'transaction_id' => 'TX-1']]);
    pagarConTarjeta($t)->assertCreated()->assertJsonPath('action.status', 'approved');

    expect(cobrosMandadosABold())->toBe(1)
        ->and(OrdersSales::count())->toBe(1)
        ->and($pedido->refresh()->payment_state)->toBe('paid')
        ->and(arrozSinApartar($t))->toBe(8)
        ->and(DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->pluck('provider_payment_id')->all())
        ->toBe(['TX-1']);
});

test('si Bold rechazó el cobro cortado, el reintento cobra de nuevo sobre el mismo pedido', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);

    $bold['consulta'] = Http::response(['payload' => ['status' => 'REJECTED']]);
    $bold['cobro'] = Http::response(['payload' => ['transaction_id' => 'TX-2', 'status' => 'PROCESSING']], 201);
    pagarConTarjeta($t)->assertCreated();

    expect(cobrosMandadosABold())->toBe(2)
        ->and(OrdersSales::count())->toBe(1)
        ->and(arrozSinApartar($t))->toBe(8);
});

test('el cobro cortado deja su pago pendiente y el barrido lo aprueba', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);
    $pedido = OrdersSales::firstOrFail();

    expect(filaEnElPanel($pedido->orderSales_id, '?status_group=pendientes'))->not->toBeNull();

    $this->travel(61)->minutes();
    $bold['consulta'] = Http::response(['payload' => ['status' => 'APPROVED', 'transaction_id' => 'TX-1']]);
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    $pago = DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->sole();
    expect($pago->payment_status)->toBe(1)
        ->and($pago->status)->toBe('approved')
        ->and($pago->provider_payment_id)->toBe('TX-1')
        ->and(filaEnElPanel($pedido->orderSales_id, '?status_group=aprobados'))->not->toBeNull();
});

test('un rechazo o anulación tardía de Bold no esconde un pedido ya pagado', function (string $tipo) {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING']], 201),
        'consulta' => Http::response(['payload' => ['status' => 'PROCESSING']])];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertCreated();
    $pedido = OrdersSales::firstOrFail();
    avisoTardioDeBold('SALE_APPROVED', 'TX-1', 'notif-1')->assertOk();
    expect($pedido->refresh()->payment_state)->toBe('paid');

    avisoTardioDeBold($tipo, 'TX-1', 'notif-2')->assertOk();

    expect($pedido->refresh()->payment_state)->toBe('paid')
        ->and(DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('payment_status'))->toBe(1)
        ->and(OrdersSales::confirmados()->count())->toBe(1);
})->with(['SALE_REJECTED', 'VOID_APPROVED']);

test('la anulación que pidió la devolución sí se registra en el pago', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING']], 201),
        'consulta' => Http::response(['payload' => ['status' => 'PROCESSING']])];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertCreated();
    avisoTardioDeBold('SALE_APPROVED', 'TX-1', 'notif-1')->assertOk();
    DB::table('payments')->where('provider_payment_id', 'TX-1')->update(['refund_status' => 'anulada']);

    avisoTardioDeBold('VOID_APPROVED', 'TX-1', 'notif-2')->assertOk();

    expect(DB::table('payments')->where('provider_payment_id', 'TX-1')->value('status'))->toBe('void_approved');
});

/** @return list<string> los tipos de aviso que recibió el comprador por ese pedido */
function avisosDelComprador(array $t, int $pedido): array
{
    return Notification::where('user_id', $t['comprador']->user_id)->get()
        ->filter(fn ($a) => (int) ($a->datos['order_id'] ?? 0) === $pedido)->pluck('tipo')->values()->all();
}

test('al comprador se le avisa cuando el banco confirma el cobro cortado', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);
    $pedido = OrdersSales::firstOrFail();

    $this->travel(61)->minutes();
    $bold['consulta'] = Http::response(['payload' => ['status' => 'APPROVED', 'transaction_id' => 'TX-1']]);
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(avisosDelComprador($t, $pedido->orderSales_id))->toBe(['pago_confirmado']);
});

test('al comprador se le avisa cuando el banco rechaza el cobro cortado', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);
    $pedido = OrdersSales::firstOrFail();

    $this->travel(61)->minutes();
    $bold['consulta'] = Http::response(['payload' => ['status' => 'REJECTED']]);
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(avisosDelComprador($t, $pedido->orderSales_id))->toBe(['pago_rechazado']);
});

test('el QR que nadie pagó no le manda aviso de rechazo al comprador', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::response(['payload' => ['transaction_id' => 'TX-1', 'status' => 'PROCESSING']], 201),
        'consulta' => Http::response(['payload' => ['status' => 'EXPIRED']])];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertCreated();

    $this->travel(61)->minutes();
    $this->artisan('pagos:vencer-cobros')->assertSuccessful();

    expect(avisosDelComprador($t, OrdersSales::firstOrFail()->orderSales_id))->toBe([]);
});

test('el aviso de Bold que rechaza el cobro cortado suelta el pedido y le avisa al comprador', function () {
    $t = tiendaConTarjeta();
    $bold = ['cobro' => Http::failedConnection('cURL error 28: timed out'), 'consulta' => null];
    boldQueCambia($bold);
    pagarConTarjeta($t)->assertStatus(503);
    $pedido = OrdersSales::firstOrFail();
    $referencia = (string) DB::table('payment_intents')->where('orderSales_id', $pedido->orderSales_id)->value('bold_reference_id');

    $cuerpo = json_encode(['id' => 'n-1', 'type' => 'SALE_REJECTED', 'subject' => 'TX-9',
        'data' => ['metadata' => ['reference' => $referencia]]]);
    $this->call('POST', '/v1/webhooks/bold', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_BOLD_SIGNATURE' => hash_hmac('sha256', base64_encode($cuerpo), 'secreto-de-prueba'),
    ], $cuerpo)->assertOk();

    expect($pedido->refresh()->payment_state)->toBe(OrdersSales::PAGO_RECHAZADO)
        ->and(DB::table('payments')->where('orderSales_id', $pedido->orderSales_id)->value('provider_payment_id'))->toBe('TX-9')
        ->and(avisosDelComprador($t, $pedido->orderSales_id))->toBe(['pago_rechazado']);
});
