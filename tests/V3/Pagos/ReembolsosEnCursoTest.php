<?php

declare(strict_types=1);

use App\Models\Payment\PaymentRefund;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El reembolso de tarjeta que Bold está revisando se cierra solo cuando Bold contesta.
beforeEach(function () {
    Bold::falso();
    Carbon::setTestNow(Carbon::parse('tomorrow 10:00', 'America/Bogota'));
});

afterEach(fn () => Carbon::setTestNow());

// Tarjeta cobrada a las 10 a. m. y cancelada a las 10 p. m.: queda el reembolso solicitado.
function reembolsoSolicitado(): PaymentRefund
{
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok'],
    ])->assertCreated()->json('order.order_id');
    Bold::avisar(Bold::referencia($id))->assertOk();
    Carbon::setTestNow(Carbon::parse('tomorrow 22:00', 'America/Bogota'));
    Sanctum::actingAs($e->vecino);
    test()->putJson("/v1/orders/{$id}/cancel")->assertOk()->assertJsonPath('devolucion', 'solicitada');

    return PaymentRefund::sole();
}

it('el barrido cierra el reembolso según lo que diga Bold', function (string $bold, string $queda) {
    $d = reembolsoSolicitado();
    Bold::$reembolso = $bold;

    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();

    $d->refresh();
    expect($d->status)->toBe($queda)->and($d->provider_refund_id)->toBe('RF-1')
        ->and($d->confirmed_at !== null)->toBe($queda === 'succeeded');
    Http::assertSent(fn ($r) => $r->method() === 'GET' && str_contains($r->url(), '/v1/payment/refund/TX-'));
})->with([
    'aprobado' => ['APPROVED', 'succeeded'],
    'rechazado' => ['REJECTED', 'failed'],
    'en revisión' => ['PROCESSING', 'pending'],
    'Bold caído' => ['caida', 'pending'],
]);

it('reintentar desde el panel un reembolso solicitado pregunta a Bold en vez de negarse', function () {
    $d = reembolsoSolicitado();
    Bold::$reembolso = 'APPROVED';
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/payments/refunds/{$d->id}/reintentar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('refund.refund_status', 'devuelta');
    expect($d->refresh()->status)->toBe('succeeded');
    // Pregunta, no vuelve a pedir el reembolso: Bold solo recibió la solicitud de la cancelación.
    expect(Http::recorded(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/v1/payment/refund')))->toHaveCount(1);
});

it('no consulta lo anulado, lo marcado a mano ni lo que nunca llegó a Bold', function () {
    $d = reembolsoSolicitado();
    $d->forceFill(['status' => 'succeeded', 'confirmed_at' => now()])->save();

    $this->artisan('pagos:consultar-devoluciones')->assertSuccessful();

    Http::assertNotSent(fn ($r) => str_contains($r->url(), '/v1/payment/refund/'));
});

it('la consulta de reembolsos está en el programador', function () {
    $tarea = collect(app(Schedule::class)->events())
        ->first(fn ($t) => str_contains((string) $t->command, 'pagos:consultar-devoluciones'));

    expect($tarea)->not->toBeNull()->and($tarea->expression)->toBe('*/30 * * * *');
});
