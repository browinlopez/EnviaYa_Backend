<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// ADR-006 hecho 17: lo cobrado sin pedido se devuelve, se asigna o se descarta desde el panel.
beforeEach(function () {
    Bold::falso();
    Carbon::setTestNow(now()->setTime(9, 0));
});

afterEach(fn () => Carbon::setTestNow());

/** @return array{0: Pedidos, 1: int, 2: int} el pedido armado, la venta y su pago sin capturar */
function cobroSinPedidoV3(bool $tarjeta = true): array
{
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $medio = $tarjeta ? ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']] : ['methods_id' => 5];
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], $medio)->assertCreated()->json('order.order_id');

    Bold::$estado = 'EXPIRED';
    Carbon::setTestNow(now()->addMinutes(61));
    test()->artisan('pagos:vencer-cobros')->assertSuccessful();
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($venta))->assertOk()->assertJsonPath('resultado', 'sin_cobro');

    return [$e, $venta, (int) DB::table('payments')->where('sale_id', $venta)->value('id')];
}

function comoGestorDePagos(string $nivel = Area::NIVEL_GESTOR): int
{
    $yo = Personas::con(4, ['nivel' => $nivel]);
    Sanctum::actingAs($yo);

    return (int) $yo->getKey();
}

/** @return list<int> */
function pendientesV3(): array
{
    return collect(test()->getJson('/v1/admin/payments?status_group=sin_capturar&per_page=100')->assertOk()->json('data'))
        ->pluck('payments_id')->all();
}

function llamadasABold(string $ruta): int
{
    return Http::recorded(fn (PeticionHttp $r) => parse_url($r->url(), PHP_URL_PATH) === $ruta)->count();
}

it('descartar pide la nota, deja quién y cuándo y lo saca de pendientes', function () {
    [, , $pago] = cobroSinPedidoV3();
    $yo = comoGestorDePagos();
    expect(pendientesV3())->toBe([$pago]);

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'no'])->assertStatus(422);
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])
        ->assertOk()->assertJsonPath('resolucion', 'descartado');

    expect(pendientesV3())->toBe([]);
    $fila = collect($this->getJson('/v1/admin/payments?status_group=sin_capturar_resueltos')->json('data'))->sole();
    expect($fila)->toMatchArray(['payments_id' => $pago, 'captura_resolucion' => 'descartado', 'captura_nota' => 'devuelto por fuera'])
        ->and($fila['captura_resuelta_at'])->not->toBeNull()
        ->and(DB::table('unmatched_capture_resolutions')->value('resolved_by'))->toBe($yo);
});

it('devolver anula la tarjeta en Bold una sola vez y no deja cambiar la decisión', function () {
    [, , $pago] = cobroSinPedidoV3();
    comoGestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertOk()
        ->assertJsonPath('resolucion', 'devuelto')->assertJsonPath('refund_status', 'anulada');
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertOk()->assertJsonPath('refund_status', 'anulada');
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'otra cosa'])->assertStatus(409);

    expect(llamadasABold('/v1/payment/void'))->toBe(1)
        ->and(DB::table('unmatched_capture_resolutions')->sole())->toMatchArray(['action' => 'refund', 'refund_status' => 'voided'])
        ->and(pendientesV3())->toBe([]);
});

it('pasadas las 9 p. m. la devolución es un reembolso solicitado', function () {
    [, , $pago] = cobroSinPedidoV3();
    Carbon::setTestNow(now()->setTime(22, 0));
    comoGestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertOk()->assertJsonPath('refund_status', 'solicitada');

    expect(llamadasABold('/v1/payment/refund'))->toBe(1)->and(llamadasABold('/v1/payment/void'))->toBe(0);
});

it('el QR no se devuelve por Bold: se descarta con la nota', function () {
    [, , $pago] = cobroSinPedidoV3(tarjeta: false);
    comoGestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/devolver")->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'Descartar'));

    expect(pendientesV3())->toBe([$pago]);
});

it('asignar captura el cobro en el mismo pedido, aparta otra vez y lo muestra a la tienda', function () {
    [$e, $venta, $pago] = cobroSinPedidoV3();
    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);
    comoGestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar", ['nota' => 'llegó tarde'])->assertOk()
        ->assertJsonPath('resolucion', 'asignado')->assertJsonPath('order_id', $venta);

    $cobrado = DB::table('payments')->where('sale_id', $venta)->where('status', 'succeeded')->sole();
    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('pending')
        ->and((float) $cobrado->amount)->toBe((float) DB::table('sales')->where('id', $venta)->value('total'))
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(2.0)
        ->and(DB::table('payments')->where('id', $pago)->value('status'))->toBe('failed')
        ->and(pendientesV3())->toBe([]);
});

it('no asigna a un pedido de otro comprador ni deja asignar dos veces a otro lado', function () {
    [, $venta, $pago] = cobroSinPedidoV3();
    $otra = cobroSinPedidoV3();
    comoGestorDePagos();

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar", ['order_id' => $otra[1]])->assertStatus(409)
        ->assertJsonPath('message', fn ($m) => str_contains($m, 'otro comprador') || str_contains($m, 'otra tienda'));
    $this->postJson('/v1/admin/payments/'.$pago.'/sin-capturar/asignar', ['order_id' => 999999])->assertStatus(409);
    expect(pendientesV3())->toContain($pago);

    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar")->assertOk()->assertJsonPath('order_id', $venta);
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/asignar", ['order_id' => $otra[1]])->assertOk()
        ->assertJsonPath('order_id', $venta);
    expect(DB::table('payments')->where('sale_id', $otra[1])->where('status', 'succeeded')->exists())->toBeFalse();
});

it('solo quien gestiona pagos resuelve, y un pago normal no es un cobro sin pedido', function () {
    [, , $pago] = cobroSinPedidoV3();
    comoGestorDePagos(Area::NIVEL_CONSULTA);
    $this->postJson("/v1/admin/payments/{$pago}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])->assertForbidden();

    $e = Pedidos::armar();
    $normal = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])->assertCreated()->json('order.order_id');
    comoGestorDePagos();
    $id = (int) DB::table('payments')->where('sale_id', $normal)->value('id');
    $this->postJson("/v1/admin/payments/{$id}/sin-capturar/descartar", ['nota' => 'devuelto por fuera'])->assertStatus(409);
    $this->postJson('/v1/admin/payments/999999/sin-capturar/descartar', ['nota' => 'devuelto por fuera'])->assertNotFound();
});
