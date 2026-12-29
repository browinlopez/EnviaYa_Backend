<?php

declare(strict_types=1);

use App\Models\Payment\PaymentRefund;
use App\Services\Ajustes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

afterEach(function () {
    Carbon::setTestNow();
    Ajustes::olvidar();
});

it('devuelve una parte de un pedido entregado a saldo a favor, por defecto', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 3);
    $linea = Devoluciones::linea($pedido);
    $antes = (float) Surtido::saldo($e->arroz)->on_hand;

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$pedido}/devolvible")->assertOk()
        ->assertJsonPath('data.destino_por_defecto', 'saldo')
        ->assertJsonPath('data.destinos', ['saldo', 'medio_original', 'efectivo']);

    $r = Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => $linea, 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    expect($r->json('data.destino'))->toBe('saldo')
        ->and($r->json('data.como_va'))->toBe('en_saldo')
        ->and($r->json('data.monto'))->toEqual(3500)
        ->and($r->json('data.saldo_a_favor'))->toEqual(3500)
        ->and((float) Surtido::saldo($e->arroz)->on_hand)->toBe($antes + 1)
        // El saldo es un libro: un abono que calza con su devolución y su refund.
        ->and(DB::table('customer_balance_movements')->where('return_id', $r->json('data.devolucion_id'))->value('type'))->toBe('abono');

    // La tienda lo ve en la ficha del cliente y el cliente en su app, tienda por tienda.
    $this->getJson("/v1/negocio/clientes/{$e->vecino->getKey()}/saldo-a-favor")->assertOk()
        ->assertJsonPath('data.saldo', 3500)->assertJsonPath('data.movimientos.0.tipo', 'abono')
        ->assertJsonPath('data.movimientos.0.order_id', $pedido);
    Sanctum::actingAs($e->vecino);
    $this->getJson('/v1/saldo-a-favor')->assertOk()->assertJsonPath('saldos.0.saldo', 3500)
        ->assertJsonPath('saldos.0.busines_id', $e->negocio->id);
    $this->getJson("/v1/saldo-a-favor/tienda/{$e->negocio->id}")->assertOk()->assertJsonPath('saldo', 3500)
        ->assertJsonPath('puede_usar', true)->assertJsonPath('motivo', null);
    expect(DB::table('notifications')->where('user_id', $e->vecino->getKey())->where('type', 'pedido_devolucion')->value('message'))
        ->toContain('saldo a favor');
});

it('la base no deja el saldo a favor en negativo ni reescribe su libro', function () {
    $e = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 2);
    Devoluciones::devolver($e, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'otro',
    ])->assertCreated();
    $cuenta = (int) DB::table('customer_balances')->where('user_id', $e->vecino->getKey())->value('id');
    $abono = (int) DB::table('customer_balance_movements')->where('customer_balance_id', $cuenta)->value('id');

    expect(fn () => DB::transaction(fn () => DB::table('customer_balance_movements')->insert([
        'customer_balance_id' => $cuenta, 'type' => 'uso', 'amount' => -3600, 'sale_id' => $pedido, 'event_key' => 'x',
    ])))->toThrow(QueryException::class, 'cannot go negative')
        ->and(fn () => DB::transaction(fn () => DB::table('customer_balance_movements')->where('id', $abono)->update(['amount' => 1])))
        ->toThrow(QueryException::class);
});

it('con tarjeta y su plata de vuelta: lo de todo el cobro va a Bold y lo parcial queda a mano', function () {
    Bold::falso();
    Ajustes::olvidar();
    Ajustes::guardar(['pasarela.bold_tarjeta_porcentaje' => 0.0299, 'pasarela.bold_tarjeta_fijo' => 300, 'pasarela.bold_iva' => 0.19], null);
    // Hoy: la base pone la fecha de la venta con su reloj, y solo se devuelve el mismo día.
    Carbon::setTestNow(Carbon::parse('today 10:00', 'America/Bogota'));
    $e = Pedidos::armar();
    $entero = Devoluciones::pedidoEntregado($e, 1, conTarjeta: true);
    $parcial = Devoluciones::pedidoEntregado($e, 2, conTarjeta: true);
    // Mismo día pero pasadas las 9 p. m.: Bold ya no anula, toca el reembolso.
    Carbon::setTestNow(Carbon::parse('today 21:30', 'America/Bogota'));

    $r = Devoluciones::devolver($e, 'pedidos', $entero, [
        'lineas' => [['linea_id' => Devoluciones::linea($entero), 'cantidad' => 1]], 'motivo' => 'danado', 'destino' => 'medio_original',
    ])->assertCreated();

    expect($r->json('data.como_va'))->toBe('solicitada')->and($r->json('data.estado'))->toBe('plata_en_camino');
    Http::assertSent(fn ($q) => $q->method() === 'POST' && str_ends_with($q->url(), '/v1/payment/refund'));
    $devolucion = (int) $r->json('data.devolucion_id');
    // Culpa de la tienda: la comisión de Bold que se pierde se le descuenta en el corte.
    expect(DB::table('returns')->where('id', $devolucion)->value('gateway_fee_payer'))->toBe('store')
        ->and((float) DB::table('returns')->where('id', $devolucion)->value('gateway_fee'))->toBeGreaterThan(0.0);

    // Cuando Bold aprueba, la devolución se cierra sola.
    Bold::$reembolso = 'APPROVED';
    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();
    expect(DB::table('returns')->where('id', $devolucion)->value('status'))->toBe('completed');

    $p = Devoluciones::devolver($e, 'pedidos', $parcial, [
        'lineas' => [['linea_id' => Devoluciones::linea($parcial), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'medio_original',
    ])->assertCreated();
    expect($p->json('data.como_va'))->toBe('por_hacer_a_mano')
        ->and(DB::table('returns')->where('id', $p->json('data.devolucion_id'))->value('gateway_fee_payer'))->toBe('platform');
    expect(Http::recorded(fn ($q) => $q->method() === 'POST' && str_ends_with($q->url(), '/v1/payment/refund')))->toHaveCount(1);

    // Reintentarla desde el panel le devolvería todo el cobro: se niega y se marca hecha a mano.
    $refund = PaymentRefund::where('return_id', $p->json('data.devolucion_id'))->sole();
    Sanctum::actingAs(Personas::con(4));
    $this->postJson("/v1/admin/payments/refunds/{$refund->id}/reintentar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409);
});

it('una tienda no devuelve pedidos de otra', function () {
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $pedido = Devoluciones::pedidoEntregado($e, 1);

    Devoluciones::devolver($otra, 'pedidos', $pedido, [
        'lineas' => [['linea_id' => Devoluciones::linea($pedido), 'cantidad' => 1]], 'motivo' => 'otro',
    ])->assertNotFound();
    Sanctum::actingAs($otra->dueno);
    $this->getJson("/v1/negocio/pedidos/{$pedido}/devolvible")->assertNotFound();
    expect(DB::table('returns')->where('sale_id', $pedido)->exists())->toBeFalse();
});
