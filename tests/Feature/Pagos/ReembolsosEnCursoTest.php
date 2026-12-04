<?php

use App\Models\Payment\Payment;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

// El reembolso de tarjeta que Bold está revisando se cierra solo cuando Bold contesta.

function reembolsoSolicitado(): Payment
{
    config(['services.bold.base_url' => 'https://api.bold.test', 'services.bold.api_key' => 'clave-de-prueba']);
    $t = pedidoCancelable(2, cobrado: true);
    DB::table('orderssales')->where('orderSales_id', $t['id'])->update(['state' => 5]);
    $pago = Payment::where('orderSales_id', $t['id'])->sole();
    $pago->forceFill(['refund_status' => 'solicitada', 'refund_reason' => 'Cancelado por el comprador'])->save();

    return $pago;
}

test('el barrido cierra el reembolso según lo que diga Bold', function (array $bold, string $queda) {
    $pago = reembolsoSolicitado();
    Http::fake(['*/v1/payment/refund/TX-COBRADO' => Http::response(...$bold)]);

    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();

    $pago->refresh();
    expect($pago->refund_status)->toBe($queda)
        ->and($pago->refunded_at !== null)->toBe($queda === 'devuelta');
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_ends_with($r->url(), '/v1/payment/refund/TX-COBRADO'));
})->with([
    'aprobado' => [[['payload' => ['status' => 'APPROVED']]], 'devuelta'],
    'rechazado: a mano' => [[['payload' => ['status' => 'REJECTED']]], 'manual'],
    'en revisión' => [[['payload' => ['status' => 'PROCESSING']]], 'solicitada'],
    'Bold caído' => [[['errors' => ['caída']], 500], 'solicitada'],
]);

test('no consulta lo anulado, lo devuelto ni lo que va a mano', function (string $estado) {
    $pago = reembolsoSolicitado();
    $pago->forceFill(['refund_status' => $estado])->save();
    Http::fake();

    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();

    Http::assertNothingSent();
    expect($pago->refresh()->refund_status)->toBe($estado);
})->with(['anulada', 'devuelta', 'manual', 'pendiente']);

test('la consulta de reembolsos corre cada media hora sin solaparse', function () {
    $tarea = collect(app(Schedule::class)->events())
        ->first(fn ($t) => str_contains((string) $t->command, 'pagos:consultar-devoluciones'));

    expect($tarea)->not->toBeNull()
        ->and($tarea->expression)->toBe('*/30 * * * *')
        ->and($tarea->withoutOverlapping)->toBeTrue();
});
