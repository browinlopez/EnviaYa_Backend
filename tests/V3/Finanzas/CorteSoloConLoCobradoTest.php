<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function qrDelMostrador(Pedidos $e): int
{
    Sanctum::actingAs($e->dueno);

    return (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
}

function conTarjetaSinCobrar(Pedidos $e): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], [
        'methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba', 'installments' => 1],
    ])->assertCreated()->json('order.order_id');
}

it('el pago en espera o rechazado no entra al corte de la tienda; lo cobrado sí', function () {
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e);
    Flota::entregar($e, $entregado, $e->domi);
    $enEspera = conTarjetaSinCobrar($e);
    $rechazado = conTarjetaSinCobrar($e);
    Bold::$estado = 'REJECTED';
    Bold::avisar(Bold::referencia($rechazado), 'SALE_REJECTED')->assertOk()->assertJsonPath('resultado', 'rechazado');
    $qrEsperando = qrDelMostrador($e);

    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $liq = (int) $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ])->assertCreated()->assertJsonPath('message', 'Liquidación generada con 1 pedido(s).')->json('id');

    expect(DB::table('settlement_items')->where('settlement_id', $liq)->pluck('sale_id')->all())->toBe([$entregado])
        ->and(DB::table('settlement_items')->whereIn('sale_id', [$enEspera, $rechazado, $qrEsperando])->count())->toBe(0);
});

it('el QR del mostrador sin pagar no entra; pagado entra al siguiente corte', function () {
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $qr = qrDelMostrador($e);
    Sanctum::actingAs(Personas::con(4));
    $hoy = now()->toDateString();
    $corte = fn () => $this->postJson('/v1/admin/settlements', [
        'type' => 'business', 'target_id' => $e->negocio->id, 'period_start' => $hoy, 'period_end' => $hoy,
    ]);

    $corte()->assertStatus(422);

    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($qr))->assertOk()->assertJsonPath('resultado', 'cobrado');
    Sanctum::actingAs(Personas::con(4));
    $liq = (int) $corte()->assertCreated()->json('id');

    expect(DB::table('settlement_items')->where('settlement_id', $liq)->pluck('sale_id')->all())->toBe([$qr]);
});
