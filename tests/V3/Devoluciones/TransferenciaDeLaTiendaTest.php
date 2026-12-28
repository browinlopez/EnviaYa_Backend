<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

// Una venta del Mostrador con QR ya pagado y un arroz devuelto por transferencia.
function devueltaPorTransferencia(Pedidos $e): array
{
    $venta = Devoluciones::delMostrador($e, 3, 'qr');
    Bold::avisar(Bold::referencia($venta))->assertOk();
    $r = Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated();

    return [$venta, (int) $r->json('data.devolucion_id'), $r];
}

it('la transferencia del Mostrador queda en la tienda y no en la lista del Administrador', function () {
    $e = Pedidos::armar();
    [$venta, $id, $r] = devueltaPorTransferencia($e);

    $r->assertJsonPath('data.destino', 'transferencia')->assertJsonPath('data.como_va', 'por_transferir_tienda')
        ->assertJsonPath('data.texto', 'Transfiérele $3.500 al cliente.')->assertJsonPath('data.estado', 'plata_en_camino');
    $refund = DB::table('payment_refunds')->where('return_id', $id)->first();
    expect($refund->status)->toBe('pending')->and($refund->provider_refund_id)->toBe("tienda:{$id}")
        ->and((float) DB::table('returns')->where('id', $id)->value('gateway_fee'))->toBe(0.0);

    // En Pagos del Administrador sale como de la tienda: ni «manual» ni algo que deba marcar hecho.
    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson("/v1/admin/payments?business_id={$e->negocio->id}&per_page=50")->assertOk()->json('data'))
        ->firstWhere('orderSales_id', $venta);
    expect($fila['refund_status'])->toBe('de_la_tienda');
    $this->postJson("/v1/admin/payments/refunds/{$refund->id}/hecha", ['reference' => 'TR-1'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409);

    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/negocio/devoluciones?pendientes=1')->assertOk()->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.devolucion_id', $id)->assertJsonPath('data.0.como_va', 'por_transferir_tienda');
    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->assertJsonPath('devoluciones.por_transferir_tienda', 1);
});

it('el corte no le descuenta la transferencia a la tienda, pero sí le devuelve la comisión', function () {
    $e = Pedidos::armar();
    [$venta, $id] = devueltaPorTransferencia($e);
    $d = DB::table('returns')->where('id', $id)->first();
    $s = DB::table('sales')->where('id', $venta)->first();

    expect((float) $d->platform_fee_back)->toBeGreaterThan(0.0)
        ->and((float) $d->paid_by_store)->toBe(3500.0)
        ->and((float) $d->settlement_adjustment)->toBe(-(float) $d->platform_fee_back);

    $c = corteDeHoyConDevoluciones($e);
    $item = collect($c['items'])->firstWhere('order_id', $venta);
    // Recibe lo cobrado menos la comisión, más la comisión de lo devuelto: la plata la puso ella.
    expect((float) $item['net'])->toBe(round((float) $s->total - (float) $s->platform_fee + (float) $d->platform_fee_back, 2))
        ->and((float) $item['comision'])->toBe(round((float) $s->platform_fee - (float) $d->platform_fee_back, 2))
        ->and(cuadraElCorte($c))->toBe((float) $c['net_payable']);
});

it('marcarla transferida la cierra y la deja en la bitácora', function () {
    $e = Pedidos::armar();
    [, $id] = devueltaPorTransferencia($e);

    Sanctum::actingAs($e->dueno);
    $this->postJson("/v1/negocio/devoluciones/{$id}/transferida", ['comprobante' => 'NEQUI-123', 'nota' => 'Por Nequi'],
        ['Idempotency-Key' => (string) Str::uuid()])->assertOk()
        ->assertJsonPath('data.devolucion_id', $id)->assertJsonPath('data.como_va', 'devuelta')->assertJsonPath('data.estado', 'hecha');

    expect(DB::table('returns')->where('id', $id)->value('status'))->toBe('completed')
        ->and(DB::table('payment_refunds')->where('return_id', $id)->value('provider_refund_id'))->toBe("tienda:{$id}:NEQUI-123");
    $log = DB::table('business_staff_log')->where('business_id', $e->negocio->id)->where('action', 'devolucion_transferida')->sole();
    expect(json_decode((string) $log->detail, true))->toMatchArray(['devolucion' => $id, 'comprobante' => 'NEQUI-123', 'nota' => 'Por Nequi']);

    $this->getJson('/v1/negocio/devoluciones?pendientes=1')->assertOk()->assertJsonPath('total', 0);
    $this->getJson('/v1/negocio/devoluciones')->assertOk()->assertJsonPath('data.0.como_va', 'devuelta');
    $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->assertJsonPath('devoluciones.por_transferir_tienda', 0);
    // Dos veces no: ya no queda nada por transferir.
    $this->postJson("/v1/negocio/devoluciones/{$id}/transferida", [], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(422);
});

it('otra tienda no ve ni marca la devolución', function () {
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    [, $id] = devueltaPorTransferencia($e);

    Sanctum::actingAs($otra->dueno);
    $this->postJson("/v1/negocio/devoluciones/{$id}/transferida", [], ['Idempotency-Key' => (string) Str::uuid()])->assertNotFound();
    $this->getJson('/v1/negocio/devoluciones?pendientes=1')->assertOk()->assertJsonPath('total', 0);
    expect(DB::table('payment_refunds')->where('return_id', $id)->value('status'))->toBe('pending');
});
