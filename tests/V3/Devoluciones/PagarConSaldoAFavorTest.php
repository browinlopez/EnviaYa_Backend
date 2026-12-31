<?php

declare(strict_types=1);

use App\Models\User;
use App\Services\Devoluciones\SaldoAFavor;
use App\Services\PinDeEntrega;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

// Deja al vecino con saldo a favor en la tienda: compra arroces, los recibe y los devuelve a saldo.
function conSaldoDe(Pedidos $e, int $arroces): float
{
    $pedido = Devoluciones::pedidoEntregado($e, $arroces);
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => $arroces]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->assertJsonPath('data.destino', 'saldo');

    return saldoDelVecino($e);
}

function saldoDelVecino(Pedidos $e): float
{
    return app(SaldoAFavor::class)->saldo($e->negocio->id, $e->vecino->getKey());
}

/** @param array<string, mixed> $extra */
function pedirConSaldo(Pedidos $e, int $arroces, mixed $usar, array $extra = []): TestResponse
{
    return $e->pedir([Pedidos::unidades($e->arroz->product_id, $arroces)], $extra + ['usar_saldo_a_favor' => $usar],
        ['Idempotency-Key' => (string) Str::uuid()]);
}

function pagos(int $venta): Collection
{
    return DB::table('payments')->where('sale_id', $venta)->orderBy('id')->get(['payment_method_id', 'amount', 'status']);
}

it('paga todo el pedido con saldo: un pago capturado «Saldo a favor» y su uso en el libro', function () {
    $e = Pedidos::armar();
    expect(conSaldoDe($e, 2))->toBe(7000.0);

    Sanctum::actingAs($e->vecino);
    $this->getJson("/v1/saldo-a-favor/tienda/{$e->negocio->id}")->assertOk()->assertJsonPath('puede_usar', true);

    $r = pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null])->assertCreated()
        ->assertJsonPath('order.pagado_con_saldo', 3500)->assertJsonPath('order.por_cobrar', 0);
    $id = (int) $r->json('order.order_id');

    $pagos = pagos($id);
    expect($pagos)->toHaveCount(1)
        ->and((int) $pagos[0]->payment_method_id)->toBe(SaldoAFavor::METODO)
        ->and($pagos[0]->status)->toBe('succeeded')
        ->and(saldoDelVecino($e))->toBe(3500.0);
    $uso = DB::table('customer_balance_movements')->where('sale_id', $id)->sole();
    expect($uso->type)->toBe('uso')->and((float) $uso->amount)->toBe(-3500.0);

    // La tienda lo ve pagado y lo entrega sin cobrar nada.
    Sanctum::actingAs($e->dueno);
    $fila = collect($this->getJson('/v1/negocio/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
    expect($fila['pagado_con_saldo'])->toEqual(3500)->and($fila['por_cobrar'])->toEqual(0)
        ->and($fila['payment_state'])->toBe('paid');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('completed');
});

it('paga una parte con saldo y el resto en efectivo: el domiciliario cobra solo lo que falta', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);

    $r = pedirConSaldo($e, 2, 3500)->assertCreated();
    $id = (int) $r->json('order.order_id');
    $total = (float) DB::table('sales')->where('id', $id)->value('total');
    $falta = round($total - 3500, 2);

    expect($r->json('order.pagado_con_saldo'))->toEqual(3500)->and($r->json('order.por_cobrar'))->toEqual($falta);
    expect(pagos($id)->map(fn ($p) => [(int) $p->payment_method_id, (float) $p->amount, $p->status])->all())
        ->toBe([[SaldoAFavor::METODO, 3500.0, 'succeeded'], [1, $falta, 'pending']])
        ->and(saldoDelVecino($e))->toBe(0.0);

    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    Sanctum::actingAs($e->domi);
    $suyo = collect($this->getJson('/v1/domiciliaries/pedidos')->assertOk()->json('orders'))->firstWhere('order_id', $id);
    expect($suyo['por_cobrar'])->toEqual($falta)->and($suyo['pagado_con_saldo'])->toEqual(3500)
        ->and($suyo['methods_id'])->toBe(1)->and($suyo['payment_state'])->toBe('pending_cash')
        // El pago con saldo ya capturado no cuenta como el cobro: `payments` sigue nulo hasta el efectivo.
        ->and($suyo['payments'])->toBeNull();

    $vistas = [
        'tienda' => fn () => collect($this->actingAs($e->dueno, 'sanctum')->getJson('/v1/negocio/pedidos')->json('orders')),
        'comprador' => fn () => collect($this->actingAs($e->vecino, 'sanctum')
            ->postJson('/v1/orders/user', ['user_id' => $e->vecino->getKey()])->json('orders')),
    ];
    foreach ($vistas as $quien => $lista) {
        $fila = $lista()->firstWhere('order_id', $id);
        expect($fila['payments'])->toBeNull("{$quien} lo ve pagado")
            ->and($fila['payment_state'])->toBe('pending_cash')->and($fila['por_cobrar'])->toEqual($falta);
    }
    Sanctum::actingAs($e->domi);

    // El QR en la puerta cobraría el total: con saldo, lo que falta va en efectivo.
    $this->postJson("/v1/domiciliaries/pedidos/{$id}/cobro-qr")->assertStatus(409)
        ->assertJsonPath('message', SaldoAFavor::SOLO_EFECTIVO);

    Flota::entregar($e, $id, $e->domi);
    expect((float) DB::table('cash_movements')->where('sale_id', $id)->where('type', 'collection')->value('amount'))->toBe($falta)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('completed');

    // Ya cobrado el efectivo, `payments` es ese cobro y no el del saldo.
    Sanctum::actingAs($e->dueno);
    $fila = collect($this->getJson('/v1/negocio/pedidos')->json('orders'))->firstWhere('order_id', $id);
    expect((int) $fila['payments']['methods_id'])->toBe(1)->and($fila['payment_state'])->toBe('paid')
        ->and($fila['por_cobrar'])->toEqual(0);
});

it('no deja usar más del saldo ni el saldo de otra tienda', function () {
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    conSaldoDe($e, 1);

    pedirConSaldo($e, 2, 5000)->assertStatus(422)->assertJsonPath('message', 'Tu saldo a favor en esta tienda es $3.500: no puedes usar $5.000.');
    // Con Bold el saldo solo sirve si cubre todo: la pasarela cobra el total del pedido.
    pedirConSaldo($e, 2, true, ['methods_id' => 2, 'payment_method' => ['token' => 'tok']])->assertStatus(422);
    pedirConSaldo($e, 1, 'mucho')->assertStatus(422)->assertJsonValidationErrors('usar_saldo_a_favor');

    // En la otra tienda no tiene saldo: con un monto falla y con «todo» no aplica nada.
    $otra->vecino = $e->vecino;
    $otra->direccion = $e->direccion;
    pedirConSaldo($otra, 1, 1000)->assertStatus(422);
    $id = (int) pedirConSaldo($otra, 1, true)->assertCreated()->assertJsonPath('order.pagado_con_saldo', 0)->json('order.order_id');
    expect(pagos($id)->pluck('payment_method_id')->map(fn ($m) => (int) $m)->all())->toBe([1])
        ->and(saldoDelVecino($e))->toBe(3500.0)
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->where('status', '<>', 'completed')->count())->toBe(0);

    // La base tampoco deja gastar en una tienda el saldo de otra.
    $cuenta = DB::table('customer_balances')->where('business_id', $e->negocio->id)->where('user_id', $e->vecino->getKey())->value('id');
    expect(fn () => DB::table('customer_balance_movements')->insert([
        'customer_balance_id' => $cuenta, 'type' => 'uso', 'amount' => -1000, 'sale_id' => $id,
        'payment_id' => DB::table('payments')->where('sale_id', $id)->value('id'), 'event_key' => 'prueba:otra',
    ]))->toThrow(QueryException::class);
});

it('dos pedidos no gastan el mismo saldo', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);

    $primero = (int) pedirConSaldo($e, 1, 3500, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    // El segundo llega con la cuenta ya gastada: el servidor revisa el saldo real bajo bloqueo.
    pedirConSaldo($e, 1, 3500, ['pickup' => true, 'address_id' => null])->assertStatus(422);

    expect(DB::table('payments')->where('payment_method_id', SaldoAFavor::METODO)
        ->whereIn('sale_id', DB::table('sales')->where('business_id', $e->negocio->id)->pluck('id'))->count())->toBe(1)
        ->and(saldoDelVecino($e))->toBe(0.0);

    // Si dos llegaran a la vez, la guardia de la base bloquea la cuenta y no la deja en negativo.
    $cuenta = DB::table('customer_balances')->where('business_id', $e->negocio->id)->where('user_id', $e->vecino->getKey())->value('id');
    expect(fn () => DB::table('customer_balance_movements')->insert([
        'customer_balance_id' => $cuenta, 'type' => 'uso', 'amount' => -3500, 'sale_id' => $primero,
        'payment_id' => DB::table('payments')->where('sale_id', $primero)->value('id'), 'event_key' => 'prueba:doble',
    ]))->toThrow(QueryException::class, 'Customer balance cannot go negative');
});

it('cancelar el pedido le devuelve el saldo al cliente', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    $id = (int) pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    expect(saldoDelVecino($e))->toBe(0.0);

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Se nos acabó'])->assertOk();

    $reverso = DB::table('customer_balance_movements')->where('sale_id', $id)->where('type', 'reverso')->sole();
    expect(saldoDelVecino($e))->toBe(3500.0)
        ->and((float) $reverso->amount)->toBe(3500.0)
        ->and(DB::table('payment_refunds')->where('id', $reverso->refund_id)->value('status'))->toBe('succeeded')
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled')
        ->and(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'pedido_cancelado')->value('message'))
        ->toContain('Te devolvimos $3.500 a tu saldo a favor');
});

it('lo devuelto de un pedido pagado con saldo vuelve al saldo', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 2);
    $id = (int) pedirConSaldo($e, 2, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    expect(saldoDelVecino($e))->toBe(0.0);

    // Aunque pidan su medio original, lo pagado con saldo vuelve al saldo.
    $r = Devoluciones::devolver($e, 'pedidos', $id, [
        'lineas' => [['linea_id' => Devoluciones::linea($id), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'medio_original',
    ])->assertCreated()->assertJsonPath('data.destino', 'saldo')->assertJsonPath('data.como_va', 'en_saldo');

    $abono = DB::table('customer_balance_movements')->where('return_id', $r->json('data.devolucion_id'))->sole();
    expect(saldoDelVecino($e))->toBe(3500.0)->and($abono->type)->toBe('abono')
        ->and(DB::table('returns')->where('id', $r->json('data.devolucion_id'))->value('status'))->toBe('completed');
});

it('con saldo y efectivo, lo devuelto en efectivo sale de la caja solo por la parte en efectivo', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    $id = (int) pedirConSaldo($e, 2, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    $r = Devoluciones::devolver($e, 'pedidos', $id, [
        'lineas' => [['linea_id' => Devoluciones::linea($id), 'cantidad' => 2]], 'motivo' => 'no_lo_quiere', 'destino' => 'efectivo',
    ])->assertCreated();
    $d = DB::table('returns')->where('id', $r->json('data.devolucion_id'))->first();

    // $3.500 salen de la caja y $3.500 vuelven al saldo, que guarda la tienda: el corte no descuenta.
    expect((float) $d->amount)->toBe(7000.0)->and((float) $d->paid_by_store)->toBe(7000.0)
        ->and(saldoDelVecino($e))->toBe(3500.0)
        ->and((float) DB::table('customer_balance_movements')->where('return_id', $d->id)->value('amount'))->toBe(3500.0)
        ->and($d->status)->toBe('completed');
});

it('el corte no le paga a la tienda lo pagado con saldo, que ya tenía, y en la tienda solo resta el efectivo', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 2);
    $todo = (int) pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $mixto = (int) pedirConSaldo($e, 2, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    foreach ([$todo, $mixto] as $id) {
        $e->mover($e->dueno, $id, 2)->assertOk();
        $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();
    }

    // El pedido con que ganó el saldo se recogió y pagó en efectivo: ese también está en la tienda.
    $antes = (float) DB::table('sales')->where('business_id', $e->negocio->id)->whereNotIn('id', [$todo, $mixto])->sum('total');
    $c = corteDeHoyConDevoluciones($e);
    $items = collect($c['items'])->keyBy('order_id');
    $neto = fn (int $id) => round((float) DB::table('sales')->where('id', $id)->value('subtotal')
        - (float) DB::table('sales')->where('id', $id)->value('platform_fee'), 2);

    // La tienda ya tenía lo pagado con saldo: VeciPa'Ya le cobra la comisión y no le paga esos $3.500.
    expect((float) $items[$todo]['net'])->toBe(round($neto($todo) - 3500, 2))
        ->and($items[$todo]['medio'])->toBe('Saldo a favor')
        ->and((float) $items[$todo]['pagado_con_saldo'])->toBe(3500.0)
        ->and($items[$mixto]['medio'])->toBe('Saldo a favor + Efectivo')
        ->and((float) $items[$mixto]['net'])->toBe(round($neto($mixto) - 3500, 2))
        // En la tienda solo entró el efectivo que faltaba, no el total.
        ->and((float) $c['cobrado_en_tienda'])->toBe($antes + 3500.0)
        ->and(cuadraElCorte($c))->toBe((float) $c['net_payable']);

    // En Mis pagos, la tienda ve aparte lo pagado con saldo, en la lista y en el detalle.
    test()->putJson("/v1/admin/settlements/{$c['id']}", ['state' => 1])->assertOk();
    Sanctum::actingAs(User::findOrFail($e->dueno->id));
    expect((float) $this->getJson('/v1/negocio/cortes')->assertOk()->json('data.0.con_saldo'))->toBe(7000.0)
        ->and((float) $this->getJson("/v1/negocio/cortes/{$c['id']}")->assertOk()->json('con_saldo'))->toBe(7000.0);
});

it('el Cierre del día y Cuánto te queda muestran el saldo a favor como un medio aparte', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    $id = (int) pedirConSaldo($e, 2, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    Sanctum::actingAs($e->dueno);
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    $pedido = collect($c['pedidos'])->firstWhere('order_id', $id);
    expect((float) $c['por_forma']['saldo_a_favor']['total'])->toBe(3500.0)
        ->and($c['por_forma']['saldo_a_favor']['pedidos'])->toBe([$id])
        ->and((float) $pedido['cobrado'])->toBe(3500.0)
        ->and((float) $pedido['pagado_con_saldo'])->toBe(3500.0)
        // El saldo no es efectivo en caja: va con lo que está por fuera de ella.
        ->and((float) $c['fuera_de_caja'])->toBeGreaterThanOrEqual(3500.0)
        ->and((float) $c['caja']['pedidos_recogidos'])->toBe(7000.0)
        ->and((float) $c['con_saldo'])->toBe(3500.0)
        ->and(round((float) $c['te_corresponde'] - (float) $c['ya_en_efectivo'] - (float) $c['fiado'] - (float) $c['transferencia']
            - (float) $c['con_saldo'] + (float) $c['devoluciones']['saldo_generado'], 2))
        ->toBe((float) $c['te_liquida']);

    $hoy = now()->toDateString();
    $q = $this->getJson("/v1/negocio/cuanto-te-queda?desde={$hoy}&hasta={$hoy}")->assertOk()->json();
    expect((float) $q['formas_de_pago']['saldo_a_favor'])->toBe(3500.0);
});

it('la cotización del carrito dice cuánto saldo se aplica y lo que queda por pagar', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    Sanctum::actingAs($e->vecino);
    $cuerpo = ['busines_id' => $e->negocio->id, 'pickup' => true, 'products' => [Pedidos::unidades($e->arroz->product_id, 2)]];

    $this->postJson('/v1/orders/cotizar', $cuerpo)->assertOk()->assertJsonPath('saldo_a_favor.disponible', 3500)
        ->assertJsonPath('saldo_a_favor.aplicado', 0)->assertJsonPath('total_a_pagar', 7000);
    $this->postJson('/v1/orders/cotizar', $cuerpo + ['usar_saldo_a_favor' => true])->assertOk()
        ->assertJsonPath('saldo_a_favor.aplicado', 3500)->assertJsonPath('saldo_a_favor.puede_usar', true)
        ->assertJsonPath('total', 7000)->assertJsonPath('total_a_pagar', 3500);
});

it('si el saldo cubre todo, el pedido no pide medio de pago ni el correo de Bold', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    DB::table('users')->where('id', $e->vecino->getKey())->update(['email' => 'juana@correo.test']);
    $e->vecino->refresh();
    $recoger = ['pickup' => true, 'address_id' => null];

    // Sin medio y sin saldo que usar, sigue pidiendo cómo pagar.
    pedirConSaldo($e, 1, null, $recoger + ['methods_id' => null])->assertStatus(422)->assertJsonValidationErrors('methods_id');
    // Sin medio, el saldo tiene que alcanzar para todo.
    pedirConSaldo($e, 2, true, $recoger + ['methods_id' => null])->assertStatus(422)->assertJsonPath('message', SaldoAFavor::SIN_MEDIO);
    // Con tarjeta y saldo que no alcanza, el correo sí importa.
    pedirConSaldo($e, 2, 2000, $recoger + ['methods_id' => 5])->assertStatus(422);

    $sinMedio = (int) pedirConSaldo($e, 1, true, $recoger + ['methods_id' => null])->assertCreated()->json('order.order_id');
    expect(pagos($sinMedio)->pluck('payment_method_id')->map(fn ($m) => (int) $m)->all())->toBe([SaldoAFavor::METODO])
        ->and(saldoDelVecino($e))->toBe(0.0);
});

it('con tarjeta y un correo que Bold no acepta, el saldo que cubre todo deja pedir', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    DB::table('users')->where('id', $e->vecino->getKey())->update(['email' => 'juana@correo.test']);
    $e->vecino->refresh();

    $id = (int) pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null, 'methods_id' => 5])->assertCreated()->json('order.order_id');
    expect(pagos($id)->pluck('payment_method_id')->map(fn ($m) => (int) $m)->all())->toBe([SaldoAFavor::METODO]);
});

it('la plata del día cuenta como cobrado solo lo que no se pagó con saldo', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);
    $id = (int) pedirConSaldo($e, 2, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    $hoy = now()->toDateString();
    Sanctum::actingAs($e->dueno);
    $r = $this->getJson("/v1/negocio/resumen-por-dia?desde={$hoy}&hasta={$hoy}")->assertOk()->json('totales');
    $vendidoHoy = (float) DB::table('sales')->where('business_id', $e->negocio->id)->where('channel', '<>', 'pos')
        ->where('status', 'completed')->sum('total');

    // Del pedido mixto solo entraron $3.500 en efectivo; los otros $3.500 eran saldo.
    expect((float) $r['cobrado'])->toBe(round($vendidoHoy - 3500, 2))
        ->and((float) $r['por_forma']['efectivo'])->toBe(round($vendidoHoy - 3500, 2));
});

it('la lista de clientes de la tienda trae el saldo a favor de cada uno en una sola consulta', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 1);

    Sanctum::actingAs($e->dueno);
    DB::enableQueryLog();
    $clientes = collect($this->getJson('/v1/negocio/creditos')->assertOk()->json('clientes'))->keyBy('user_id');
    $consultas = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'v_customer_balances'))->count();
    DB::disableQueryLog();

    // Sin afiliarse ni tener cupo, quien tiene saldo sale en la lista para que la tienda lo vea.
    expect((float) $clientes[$e->vecino->getKey()]['saldo_a_favor'])->toBe(3500.0)
        ->and($clientes[$e->vecino->getKey()]['afiliado'])->toBeFalse()
        ->and($consultas)->toBe(1);
});

it('en Terminados lo pagado con saldo sale en «Saldo a favor» y no en «Pagado en la app»', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 2);
    Sanctum::actingAs($e->vecino);
    $id = (int) pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    Sanctum::actingAs($e->dueno);
    $hoy = now('America/Bogota')->toDateString();
    $ids = fn (string $pago) => collect($this->getJson("/v1/negocio/pedidos/historial?desde={$hoy}&hasta={$hoy}&pago={$pago}")
        ->assertOk()->json('pedidos.data'))->pluck('orderSales_id')->all();

    expect($ids('saldo'))->toContain($id)->and($ids('app'))->not->toContain($id);
});

it('el informe de ventas dice cuánto se pagó con saldo a favor ese día', function () {
    $e = Pedidos::armar();
    conSaldoDe($e, 2);
    Sanctum::actingAs($e->vecino);
    $id = (int) pedirConSaldo($e, 1, true, ['pickup' => true, 'address_id' => null])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    Sanctum::actingAs($e->dueno);
    $hoy = now('America/Bogota')->toDateString();
    $r = $this->getJson("/v1/negocio/resumen-por-dia?desde={$hoy}&hasta={$hoy}")->assertOk();

    expect((float) $r->json('totales.pagado_con_saldo'))->toBe(3500.0)
        ->and((float) $r->json('dias.0.pagado_con_saldo'))->toBe(3500.0);
});
