<?php

declare(strict_types=1);

use App\Events\PaymentStatusUpdated;
use App\Services\Ajustes;
use App\Services\CobrosVencidos;
use App\Services\MediosDePago;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Datafono;

beforeEach(function () {
    Ajustes::olvidar();
    MediosDePago::olvidar();
    Datafono::falso();
    Datafono::encender();
});

/** @param array<string, mixed> $extra */
function ventaConDatafono(int $productoId, array $extra = []): TestResponse
{
    return test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => 2]], 'forma_de_pago' => 'datafono',
    ] + $extra, ['Idempotency-Key' => (string) Str::uuid()]);
}

/** @param array<string, mixed> $cuerpo */
function reenviarAlDatafono(int $venta, array $cuerpo = []): TestResponse
{
    return test()->postJson("/v1/negocio/ventas-mostrador/{$venta}/cobro-datafono", $cuerpo, ['Idempotency-Key' => (string) Str::uuid()]);
}

it('la venta con datáfono espera sin tocar el kardex y el aviso MDT- la cobra con su comisión', function () {
    Ajustes::guardar(['pasarela.bold_datafono_porcentaje' => 0.03, 'pasarela.bold_datafono_fijo' => 0], null);
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    $datafono = Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);

    $r = ventaConDatafono($arroz->product_id)->assertCreated()
        ->assertJsonPath('data.forma_de_pago', 'datafono')->assertJsonPath('data.estado_pago', 'esperando')
        ->assertJsonPath('data.datafono', ['id' => $datafono, 'name' => 'Datáfono SERIAL-A'])
        ->assertJsonPath('data.medio', 'qr')->assertJsonPath('data.total', 7000);
    $id = (int) $r->json('data.venta_id');

    expect(Datafono::$enviados)->toHaveCount(1)
        ->and(Datafono::$enviados[0])->toMatchArray(['reference' => "MDT-{$id}", 'payment_method' => 'PAY_BY_QR_BOLD',
            'terminal_serial' => 'SERIAL-A'])
        ->and(Datafono::$enviados[0]['amount']['total_amount'])->toBe(7000)
        ->and(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);

    Datafono::avisar(Datafono::aviso("MDT-{$id}"))->assertOk()->assertJsonPath('resultado', 'cobrado');

    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada')
        ->assertJsonPath('data.forma_de_pago', 'datafono');
    $pago = DB::table('payments')->where('sale_id', $id)->first();
    $venta = DB::table('sales')->where('id', $id)->first();
    expect($venta->status)->toBe('completed')
        ->and((float) $venta->platform_fee)->toBe(round(7000 * (float) Ajustes::valor('operacion.comision_plataforma')))
        ->and($pago->payment_method_id)->toBe(8)->and($pago->status)->toBe('succeeded')
        ->and((float) $pago->gateway_fee)->toBe(210.0)
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(8.0);

    $this->getJson('/v1/negocio/ventas-mostrador')->assertOk()->assertJsonPath('data.ventas.0.forma_de_pago', 'datafono')
        ->assertJsonPath('data.total', 7000);
});

it('rechazada, la venta sigue abierta y se reenvía con tarjeta con otra referencia', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');

    Datafono::avisar(Datafono::aviso("MDT-{$id}", 'SALE_REJECTED'))->assertOk()->assertJsonPath('resultado', 'rechazado');
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'rechazada');
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending');

    reenviarAlDatafono($id, ['medio' => 'tarjeta'])->assertCreated()
        ->assertJsonPath('data.estado_pago', 'esperando')->assertJsonPath('data.medio', 'tarjeta')
        ->assertJsonPath('data.forma_de_pago', 'datafono');
    expect(Datafono::$enviados)->toHaveCount(2)
        ->and(Datafono::$enviados[1])->toMatchArray(['reference' => "MDT-{$id}-2", 'payment_method' => 'POS']);

    // Lo mismo otra vez no manda otro cobro: Bold no deja retirar el que ya está en el datáfono.
    reenviarAlDatafono($id, ['medio' => 'tarjeta'])->assertCreated();
    expect(Datafono::$enviados)->toHaveCount(2);

    Datafono::avisar(Datafono::aviso("MDT-{$id}-2"))->assertOk()->assertJsonPath('resultado', 'cobrado');
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');
    reenviarAlDatafono($id)->assertStatus(409);
});

it('si el cliente paga el primero después de cambiar a tarjeta, ese pago vale', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');

    reenviarAlDatafono($id, ['medio' => 'tarjeta'])->assertCreated()->assertJsonPath('data.medio', 'tarjeta');
    Datafono::avisar(Datafono::aviso("MDT-{$id}"))->assertOk()->assertJsonPath('resultado', 'cobrado');

    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('completed')
        ->and(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1)
        ->and(DB::table('payments')->where('sale_id', $id)->where('status', 'pending')->count())->toBe(0);
});

it('la venta que nadie pagó en el datáfono se cancela y no cuenta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');

    $this->postJson("/v1/negocio/ventas-mostrador/{$id}/cancelar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('message', 'Venta cancelada');
    $venta = DB::table('sales')->where('id', $id)->first();
    expect($venta->status)->toBe('cancelled')->and($venta->cancellation_reason)->toBe('No se pagó con el datáfono')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(10.0);
    $this->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'cancelada');
    reenviarAlDatafono($id)->assertStatus(409);
});

it('sin datáfonos guardados no se anota la venta y dice dónde agregarlo', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);

    ventaConDatafono($arroz->product_id)->assertStatus(422)->assertJsonPath('code', 'sin_datafono')
        ->assertJsonPath('message', 'Agrega tu datáfono en Domiciliarios → Datáfonos de la tienda.');
    expect(DB::table('sales')->where('business_id', $negocio->id)->count())->toBe(0)
        ->and(Datafono::$enviados)->toBe([]);
});

it('con varios datáfonos pide escoger, y con el escogido lo manda a ese', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    $a = Datafono::guardar($negocio->id, 'SERIAL-A');
    $b = Datafono::guardar($negocio->id, 'SERIAL-B');
    Sanctum::actingAs($dueno);

    ventaConDatafono($arroz->product_id)->assertStatus(422)->assertJsonPath('code', 'datafono_por_escoger')
        ->assertJsonPath('reason', 'escoger_datafono')
        ->assertJsonPath('datafonos', [['id' => $a, 'name' => 'Datáfono SERIAL-A'], ['id' => $b, 'name' => 'Datáfono SERIAL-B']]);
    expect(DB::table('sales')->where('business_id', $negocio->id)->count())->toBe(0);

    ventaConDatafono($arroz->product_id, ['datafono_id' => $b, 'medio' => 'tarjeta'])->assertCreated()
        ->assertJsonPath('data.datafono.id', $b)->assertJsonPath('data.medio', 'tarjeta');
    expect(Datafono::$enviados[0])->toMatchArray(['terminal_serial' => 'SERIAL-B', 'payment_method' => 'POS']);
});

it('si ese medio no está activo en el datáfono lo dice y la venta no queda abierta', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    Datafono::$error = 'AP003';

    ventaConDatafono($arroz->product_id)->assertStatus(422)->assertJsonPath('code', 'medio_no_activo')
        ->assertJsonPath('message', 'Ese medio no está activo en tu datáfono: actívalo en la app de Bold o cobra de la otra forma.');
    expect(DB::table('sales')->where('business_id', $negocio->id)->value('status'))->toBe('cancelled');
});

it('en el Cierre del día el datáfono del mostrador va fuera de la caja', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'efectivo'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');
    Datafono::avisar(Datafono::aviso("MDT-{$id}"))->assertOk();

    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk();
    expect((float) $c->json('caja.mostrador_efectivo'))->toBe(3500.0)
        ->and((float) $c->json('caja.debes_tener'))->toBe(3500.0)
        ->and((float) $c->json('mostrador.qr'))->toBe(7000.0)
        ->and((float) $c->json('fuera_de_caja'))->toBe(7000.0)
        ->and((float) $c->json('mostrador.comision'))->toBe((float) DB::table('sales')->where('id', $id)->value('platform_fee'));

    $cuenta = $this->getJson('/v1/negocio/cuanto-te-queda?periodo=semana')->assertOk();
    expect((float) $cuenta->json('formas_de_pago.mostrador_qr'))->toBe(7000.0)
        ->and((float) $cuenta->json('formas_de_pago.mostrador_efectivo'))->toBe(3500.0);
});

it('el rechazado que nadie reenvió no deja la venta abierta para siempre', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');
    Datafono::avisar(Datafono::aviso("MDT-{$id}", 'SALE_REJECTED'))->assertOk();

    app(CobrosVencidos::class)->barrer();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('pending');

    Carbon::setTestNow(now()->addHours(2));
    app(CobrosVencidos::class)->barrer();
    expect(DB::table('sales')->where('id', $id)->value('status'))->toBe('cancelled');
});

it('el aviso MDT- pagado o rechazado sale en vivo por el canal de la venta, como el QR del mostrador', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Datafono::guardar($negocio->id, 'SERIAL-A');
    Sanctum::actingAs($dueno);
    $id = (int) ventaConDatafono($arroz->product_id)->assertCreated()->json('data.venta_id');
    Event::fake([PaymentStatusUpdated::class]);

    Datafono::avisar(Datafono::aviso("MDT-{$id}", 'SALE_REJECTED'))->assertOk();
    Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $e) => $e->broadcastOn()->name === "private-order.{$id}"
        && $e->payment->status === 'failed');

    reenviarAlDatafono($id)->assertCreated();
    Datafono::avisar(Datafono::aviso("MDT-{$id}-2"))->assertOk();
    Event::assertDispatched(PaymentStatusUpdated::class, fn (PaymentStatusUpdated $e) => $e->broadcastOn()->name === "private-order.{$id}"
        && $e->payment->status === 'succeeded');
});
