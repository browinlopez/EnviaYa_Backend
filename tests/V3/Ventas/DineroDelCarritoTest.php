<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\Ajustes;
use App\Services\PagoEnLinea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Auditoría del dinero del carrito: lo cotizado, lo guardado y lo cobrado tienen que ser lo mismo.

// Las reglas vigentes en producción, para no probar contra los valores de fábrica.
function reglasDeProduccion(bool $bono = true): void
{
    Ajustes::guardar([
        'operacion.tarifa_domicilio' => 1500, 'operacion.radio_base_km' => 1.5, 'operacion.paso_km' => 1,
        'operacion.paso_precio' => 1000, 'operacion.radio_maximo_km' => 6, 'operacion.reparto_domiciliario' => 0,
        'operacion.bono_bienvenida_activo' => $bono, 'operacion.bono_bienvenida_porcentaje' => 0.2,
        'operacion.bono_bienvenida_tope' => 4000, 'operacion.bono_bienvenida_domicilios_gratis' => 3,
        'operacion.bono_bienvenida_dias' => 7,
    ], null);
}

beforeEach(function () {
    Ajustes::olvidar();
    Bold::falso();
});

// La transacción deshace las reglas guardadas, pero no su caché: la siguiente prueba la heredaba.
afterEach(fn () => Ajustes::olvidar());

// La dirección del vecino a tantos kilómetros al norte de la tienda.
function aKilometros(Pedidos $e, float $km): void
{
    $e->direccion->update(['latitude' => Tiendas::LAT + $km / 111.19493, 'longitude' => Tiendas::LNG]);
}

/** @param list<array<string, mixed>> $lineas */
function cotizarCarrito(Pedidos $e, array $lineas, array $extra = []): TestResponse
{
    Sanctum::actingAs($e->vecino);

    return test()->postJson('/v1/orders/cotizar', $extra + [
        'busines_id' => $e->negocio->id, 'products' => $lineas, 'address_id' => $e->direccion->id,
    ]);
}

// Lo que dice la cotización es lo que queda en la venta, y la venta cuadra consigo misma.
function igualALaCotizacion(int $venta, array $cotizado): void
{
    $fila = DB::table('sales')->where('id', $venta)->first(['subtotal', 'discount', 'delivery_fee', 'total']);
    $lineas = (float) DB::table('sale_items')->where('sale_id', $venta)->sum('line_total');
    $descuentos = (float) DB::table('sale_discounts')->where('sale_id', $venta)->sum('amount');

    expect((float) $fila->total)->toBe((float) $cotizado['total'])
        ->and((float) $fila->delivery_fee)->toBe((float) $cotizado['domicilio'])
        ->and((float) $fila->discount)->toBe((float) $cotizado['descuento'])
        ->and((float) $fila->subtotal)->toBe((float) $cotizado['subtotal'])
        ->and((float) $fila->subtotal)->toBe($lineas)
        ->and((float) $fila->discount)->toBe($descuentos)
        ->and((float) $fila->total)->toBe((float) $fila->subtotal - (float) $fila->discount + (float) $fila->delivery_fee)
        ->and((float) $fila->total)->toBe(round((float) $fila->total))
        ->and((float) $fila->total)->toBeGreaterThanOrEqual(0.0);
}

/** @param list<array<string, mixed>> $lineas */
function cotizarYPedir(Pedidos $e, array $lineas, array $extra = []): array
{
    $cotizado = cotizarCarrito($e, $lineas, $extra)->assertOk()->json();
    $id = (int) $e->pedir($lineas, $extra + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');
    igualALaCotizacion($id, $cotizado);

    return [$id, $cotizado];
}

function cuponFijo(string $codigo, float $valor, array $extra = []): void
{
    Sanctum::actingAs(Personas::con(4));
    test()->postJson('/v1/admin/marketing/coupons', $extra + [
        'code' => $codigo, 'type' => 'fixed', 'value' => $valor, 'starts_at' => now()->subDay()->toDateString(),
        'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated();
}

function creditosLibres(Pedidos $e): int
{
    return DB::table('delivery_credits')->where('user_id', $e->vecino->getKey())->where('status', 1)
        ->whereNull('used_sale_id')->count();
}

function ventasDe(Pedidos $e): int
{
    return DB::table('sales')->where('business_id', $e->negocio->id)->count();
}

function qr(): array
{
    return ['methods_id' => 5];
}

it('cotizar y pedir dan el mismo domicilio en cada escalón de distancia', function (float $km, float $tarifa) {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();
    aKilometros($e, $km);

    [, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 2)]);

    expect((float) $cotizado['domicilio'])->toBe($tarifa)->and((float) $cotizado['total'])->toBe(7000 + $tarifa);
})->with([
    'a 500 m' => [0.5, 1500.0],
    'a 1,4 km' => [1.4, 1500.0],
    'a 1,6 km' => [1.6, 2500.0],
    'a 2,4 km' => [2.4, 2500.0],
    'a 2,6 km' => [2.6, 3500.0],
    'a 4,5 km' => [4.5, 4500.0],
    'a 5,9 km' => [5.9, 6500.0],
]);

it('fuera de los 6 km la cotización avisa y el pedido no se crea', function () {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();
    aKilometros($e, 6.4);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 1)];

    cotizarCarrito($e, $lineas)->assertOk()->assertJsonPath('reparte', false);
    $e->pedir($lineas)->assertStatus(422)->assertJsonPath('reason', 'out_of_range');

    expect(ventasDe($e))->toBe(0);
});

it('el 20 % de bienvenida con centavos se cobra en pesos enteros y Bold lo captura', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $raro = Surtido::oferta($e->negocio, 12347, 10);

    [$id, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($raro->product_id, 1)], qr());

    expect((float) $cotizado['descuento_bienvenida'])->toBe(round((float) $cotizado['descuento_bienvenida']))
        ->and((float) $cotizado['domicilio'])->toBe(0.0)
        ->and((float) Bold::$cobrado[Bold::referencia($id)]['total_amount'])->toBe((float) $cotizado['total'])
        ->and((float) DB::table('payments')->where('sale_id', $id)->value('amount'))->toBe((float) $cotizado['total']);
    Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');
});

it('el bono de bienvenida no pasa de su tope', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $caro = Surtido::oferta($e->negocio, 30000, 10);

    [, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($caro->product_id, 2)]);

    expect((float) $cotizado['descuento_bienvenida'])->toBe(4000.0)->and((float) $cotizado['total'])->toBe(56000.0);
});

it('bono, cupón y promoción apilados no pasan del subtotal ni dejan el total negativo', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/promociones', [
        'texto' => 'Mitad de precio', 'productos' => [$e->arroz->product_id],
        'tipo' => 'porcentaje', 'porcentaje' => 50, 'hasta' => 'semana',
    ])->assertCreated();
    cuponFijo('REGALO', 50000);

    [$id, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 2)], qr() + ['coupon_code' => 'REGALO']);

    expect((float) $cotizado['descuento'])->toBe(7000.0)->and((float) $cotizado['total'])->toBe(0.0)
        ->and(Bold::$cobrado)->toBe([])
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending');
});

it('recoger en tienda cotiza y cobra lo mismo, sin domicilio y con la bienvenida', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();

    [, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 3)], ['pickup' => true, 'address_id' => null]);

    expect((float) $cotizado['domicilio'])->toBe(0.0)->and((float) $cotizado['total'])->toBe(8400.0);
});

it('lo pedido por valor y por peso cotiza y cobra lo mismo', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    DB::table($e->queso->getTable())->where('id', $e->queso->id)->update(['allows_value_based_sale' => true]);

    cotizarYPedir($e, [
        ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => 3333],
        ['product_id' => $e->arroz->product_id, 'amount' => 1],
    ]);
    cotizarYPedir($e, [['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 0.333]]);
});

it('el segundo pedido con un domicilio gratis guardado cotiza y cobra lo mismo', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 1)]);

    [, $cotizado] = cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 1)]);

    expect((float) $cotizado['domicilio'])->toBe(0.0)->and((float) $cotizado['descuento'])->toBe(0.0)
        ->and(creditosLibres($e))->toBe(2);
});

it('un total esperado distinto por más de $1 es un 409 sin efectos', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $total = (float) cotizarCarrito($e, $lineas)->assertOk()->json('total');
    $antes = Surtido::saldo($e->arroz);

    $e->pedir($lineas, ['expected_total' => $total + 2])->assertStatus(409);
    $e->pedir($lineas, ['expected_total' => $total - 2])->assertStatus(409);

    expect(ventasDe($e))->toBe(0)->and(creditosLibres($e))->toBe(0)
        ->and(Surtido::saldo($e->arroz))->toEqual($antes);
    $e->pedir($lineas, ['expected_total' => $total])->assertCreated();
});

it('el precio que cambia entre cotizar y pedir da 409, y sin total esperado se cobra el nuevo', function () {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $total = (float) cotizarCarrito($e, $lineas)->assertOk()->json('total');
    DB::table($e->arroz->getTable())->where('id', $e->arroz->id)->update(['price' => 4000]);

    $e->pedir($lineas, ['expected_total' => $total])->assertStatus(409)->assertJsonPath('total', 9500);
    $id = (int) $e->pedir($lineas)->assertCreated()->json('order.order_id');

    expect((float) DB::table('sales')->where('id', $id)->value('total'))->toBe(9500.0);
});

it('el efectivo con que paga se guarda solo si alcanza y solo contra entrega', function (array $extra, ?float $guardado) {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $extra)->assertCreated()->json('order.order_id');

    expect(DB::table('payments')->where('sale_id', $id)->value('cash_tendered'))
        ->toBe($guardado === null ? null : number_format($guardado, 2, '.', ''));
})->with([
    'justo' => [['cash_tendered' => 8500], 8500.0],
    'con vuelto' => [['cash_tendered' => 10000], 10000.0],
    'menos que el total' => [['cash_tendered' => 5000], null],
    'en cero' => [['cash_tendered' => 0], null],
    'con QR' => [['cash_tendered' => 50000, 'methods_id' => 5], null],
]);

it('rechaza lo que no se puede cobrar y no deja venta', function (Closure $linea, array $extra = []) {
    reglasDeProduccion();
    $e = Pedidos::armar();

    $e->pedir([$linea($e)], $extra)->assertStatus(422);
    cotizarCarrito($e, [$linea($e)])->assertStatus(422);

    expect(ventasDe($e))->toBe(0)->and(creditosLibres($e))->toBe(0);
})->with([
    'cantidad cero' => [fn (Pedidos $e) => Pedidos::unidades($e->arroz->product_id, 0)],
    'cantidad negativa' => [fn (Pedidos $e) => Pedidos::unidades($e->arroz->product_id, -3)],
    'cantidad decimal' => [fn (Pedidos $e) => ['product_id' => $e->arroz->product_id, 'amount' => 1.5]],
    'cantidad enorme' => [fn (Pedidos $e) => Pedidos::unidades($e->arroz->product_id, 1001)],
    'peso enorme' => [fn (Pedidos $e) => ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => 5001]],
    'valor negativo' => [fn (Pedidos $e) => ['product_id' => $e->queso->product_id, 'amount' => 1, 'pedido_por' => 'valor', 'requested_value' => -5000]],
    'producto de otra tienda' => [fn (Pedidos $e) => Pedidos::unidades(Surtido::oferta(Tiendas::crear(), 1000, 5)->product_id, 1)],
    'producto inactivo' => [function (Pedidos $e) {
        DB::table($e->arroz->getTable())->where('id', $e->arroz->id)->update(['is_active' => false]);

        return Pedidos::unidades($e->arroz->product_id, 1);
    }],
    'producto en $0' => [function (Pedidos $e) {
        DB::table($e->arroz->getTable())->where('id', $e->arroz->id)->update(['price' => 0]);

        return Pedidos::unidades($e->arroz->product_id, 1);
    }],
]);

it('el doble envío con la misma clave no cobra, ni descuenta, ni gasta dos veces', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    cuponFijo('UNAVEZ', 1000, ['max_uses_per_user' => 1]);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $clave = ['Idempotency-Key' => (string) Str::uuid()];

    $primera = $e->pedir($lineas, ['coupon_code' => 'UNAVEZ'] + qr(), $clave)->assertCreated()->json('order.order_id');
    $segunda = $e->pedir($lineas, ['coupon_code' => 'UNAVEZ'] + qr(), $clave)->assertCreated()->json('order.order_id');

    expect($segunda)->toBe($primera)->and(ventasDe($e))->toBe(1)->and(count(Bold::$cobrado))->toBe(1)
        ->and(DB::table('sale_discounts')->where('type', 'coupon')->count())->toBe(1)
        ->and(DB::table('delivery_credits')->where('user_id', $e->vecino->getKey())->count())->toBe(3);
});

// Ya hizo su primera compra y le queda un solo domicilio gratis, el que un intento fallido quemaba.
function conUnCreditoLibre(Pedidos $e): void
{
    cotizarYPedir($e, [Pedidos::unidades($e->arroz->product_id, 1)]);
    $libres = DB::table('delivery_credits')->where('user_id', $e->vecino->getKey())->whereNull('used_sale_id')->orderBy('id')->pluck('id');
    DB::table('delivery_credits')->whereIn('id', $libres->slice(1)->all())->update(['status' => 0]);
    expect(creditosLibres($e))->toBe(1);
}

function reservasActivas(Pedidos $e): float
{
    return (float) DB::table('inventory_reservations')->where('business_id', $e->negocio->id)->where('status', 'active')->sum('quantity');
}

it('reintentar tras un QR que Bold no abre cobra lo mismo, con la bienvenida y los créditos', function (bool $primera) {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $primera || conUnCreditoLibre($e);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $cotizado = cotizarCarrito($e, $lineas)->assertOk()->json();

    Bold::$cerrada = true;
    $e->pedir($lineas, qr() + ['expected_total' => $cotizado['total']])->assertStatus(422);
    Bold::$cerrada = false;

    expect(cotizarCarrito($e, $lineas)->assertOk()->json())->toEqual($cotizado);
    $id = (int) $e->pedir($lineas, qr() + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');

    igualALaCotizacion($id, $cotizado);
    expect(creditosLibres($e))->toBe($primera ? 3 : 0)->and(reservasActivas($e))->toBe($primera ? 2.0 : 3.0);
})->with(['primera compra' => true, 'con un domicilio gratis' => false]);

it('reintentar tras dejar un QR sin pagar anula el intento viejo y cobra lo mismo', function (bool $primera, array $medio) {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $primera || conUnCreditoLibre($e);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $cotizado = cotizarCarrito($e, $lineas)->assertOk()->json();
    $viejo = (int) $e->pedir($lineas, qr() + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');
    $reservado = reservasActivas($e);

    expect(cotizarCarrito($e, $lineas)->assertOk()->json())->toEqual($cotizado);
    $id = (int) $e->pedir($lineas, $medio + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');

    igualALaCotizacion($id, $cotizado);
    expect(DB::table('sales')->where('id', $viejo)->value('status'))->toBe('cancelled')
        ->and(DB::table('payments')->where('sale_id', $viejo)->value('status'))->toBe('cancelled')
        ->and(creditosLibres($e))->toBe($primera ? 3 : 0)
        ->and(DB::table('delivery_credits')->where('user_id', $e->vecino->getKey())->where('status', 1)->count())->toBe($primera ? 3 : 1)
        ->and(reservasActivas($e))->toBe($reservado);
})->with([
    'primera compra, otra vez QR' => [true, ['methods_id' => 5]],
    'primera compra, ahora en efectivo' => [true, ['methods_id' => 1]],
    'con un domicilio gratis, otra vez QR' => [false, ['methods_id' => 5]],
    'con un domicilio gratis, ahora en efectivo' => [false, ['methods_id' => 1]],
]);

it('el QR sin pagar de otra tienda o ya cobrado no se anula al pedir de nuevo', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $otra->vecino = $e->vecino;
    $otra->direccion = $e->direccion;
    $lineas = [Pedidos::unidades($e->arroz->product_id, 1)];
    $ajeno = (int) $otra->pedir([Pedidos::unidades($otra->arroz->product_id, 1)], qr())->assertCreated()->json('order.order_id');
    $cobrado = (int) $e->pedir($lineas, qr())->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($cobrado))->assertOk()->assertJsonPath('resultado', 'cobrado');

    $e->pedir($lineas, qr())->assertCreated();

    expect(DB::table('sales')->where('id', $ajeno)->value('status'))->toBe('draft')
        ->and(DB::table('sales')->where('id', $cobrado)->value('status'))->toBe('pending');
});

it('si Bold no contestó y luego dice que no cobró, el reintento cobra lo mismo', function () {
    reglasDeProduccion();
    $e = Pedidos::armar();
    conUnCreditoLibre($e);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $cotizado = cotizarCarrito($e, $lineas)->assertOk()->json();

    Bold::$sinRespuesta = true;
    $e->pedir($lineas, qr() + ['expected_total' => $cotizado['total']])->assertStatus(503)
        ->assertJsonPath('reason', 'cobro_sin_confirmar');
    Bold::$sinRespuesta = false;
    $viejo = (int) DB::table('sales')->where('business_id', $e->negocio->id)->max('id');
    Bold::$porReferencia[Bold::referencia($viejo)] = ['status' => 'REJECTED'];

    expect(cotizarCarrito($e, $lineas)->assertOk()->json())->toEqual($cotizado);
    $id = (int) $e->pedir($lineas, qr() + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');

    igualALaCotizacion($id, $cotizado);
    expect($id)->not->toBe($viejo)->and(creditosLibres($e))->toBe(0)->and(reservasActivas($e))->toBe(3.0);
});

/** @param list<array<string, mixed>> $items */
function preordenPactada(Pedidos $e, array $items): int
{
    $tarjeta = [
        'type' => 'preorder', 'preorder_id' => 1733100000002, 'de' => 'cliente', 'status' => 'pending',
        'business' => ['business_id' => $e->negocio->id, 'name' => $e->negocio->name, 'logo' => null],
        'items' => $items, 'total' => 0,
    ];
    Sanctum::actingAs($e->vecino);
    $mensaje = (int) test()->postJson('/v1/chats/send-message', [
        'user_id' => $e->vecino->getKey(), 'recipient_id' => $e->dueno->getKey(),
        'busines_id' => $e->negocio->id, 'content' => json_encode($tarjeta),
    ])->assertCreated()->json('data.message_id');
    Sanctum::actingAs($e->dueno);
    $pactados = array_map(fn (array $i) => [...$i, 'price' => $i['price'] - 500], $items);
    test()->postJson('/v1/chats/updateMessage', ['message_id' => $mensaje, 'content' => [...$tarjeta, 'items' => $pactados, 'status' => 'confirmed']])
        ->assertOk();

    return $mensaje;
}

it('la preorden con precio pactado cotiza y cobra lo mismo, también al reintentar el QR', function (bool $primera) {
    reglasDeProduccion();
    $e = Pedidos::armar();
    $primera || conUnCreditoLibre($e);
    $mensaje = preordenPactada($e, [['product_id' => $e->arroz->product_id, 'name' => 'Arroz', 'image' => null, 'quantity' => 2, 'price' => 3500]]);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $extra = ['preorder_message_id' => $mensaje];
    $cotizado = cotizarCarrito($e, $lineas, $extra)->assertOk()->json();
    expect((float) $cotizado['subtotal'])->toBe(6000.0);
    $viejo = (int) $e->pedir($lineas, $extra + qr() + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');

    expect(cotizarCarrito($e, $lineas, $extra)->assertOk()->json())->toEqual($cotizado);
    $id = (int) $e->pedir($lineas, $extra + ['methods_id' => 1, 'expected_total' => $cotizado['total']])
        ->assertCreated()->json('order.order_id');

    igualALaCotizacion($id, $cotizado);
    expect(DB::table('sales')->where('id', $viejo)->value('status'))->toBe('cancelled')
        ->and(creditosLibres($e))->toBe($primera ? 3 : 0);
})->with(['primera compra' => true, 'con un domicilio gratis' => false]);

it('el cupón de un solo uso que apartó el QR sin pagar sigue sirviendo al reintentar', function () {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();
    cuponFijo('UNICO', 1000, ['max_uses_per_user' => 1]);
    $lineas = [Pedidos::unidades($e->arroz->product_id, 2)];
    $extra = ['coupon_code' => 'UNICO'];
    $cotizado = cotizarCarrito($e, $lineas, $extra)->assertOk()->json();
    $e->pedir($lineas, $extra + qr() + ['expected_total' => $cotizado['total']])->assertCreated();

    expect(cotizarCarrito($e, $lineas, $extra)->assertOk()->json())->toEqual($cotizado);
    $id = (int) $e->pedir($lineas, $extra + qr() + ['expected_total' => $cotizado['total']])->assertCreated()->json('order.order_id');

    igualALaCotizacion($id, $cotizado);
});

it('un total con centavos no se manda a Bold redondeado', function () {
    reglasDeProduccion(bono: false);
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    DB::table('sales')->where('id', $id)->update(['delivery_fee' => 1500.4]);

    expect(fn () => app(PagoEnLinea::class)->prepararCobro(OrdersSales::findOrFail($id), PagoEnLinea::QR))
        ->toThrow(RuntimeException::class, 'centavos');
    expect(DB::table('payment_intents')->where('sale_id', $id)->exists())->toBeFalse();
});
