<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

afterEach(fn () => Carbon::setTestNow());

it('la venta de mostrador abre la caja automática una vez por día, descuenta el kardex y cobra en caja', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    $queso = Surtido::oferta($negocio, 9000, 6, ['sale_unit' => 'libra']);
    Sanctum::actingAs($dueno);

    $r = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [
            ['products_id' => $arroz->product_id, 'amount' => 2],
            ['products_id' => $queso->product_id, 'pedido_por' => 'cantidad', 'requested_qty' => 0.5],
        ],
        'forma_de_pago' => 'efectivo',
        'cash_tendered' => 20000,
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    expect($r->json('data.total'))->toEqual(11500)
        ->and($r->json('data.forma_de_pago'))->toBe('efectivo')
        ->and($r->json('data.change_given'))->toEqual(8500)
        ->and(array_keys($r->json('data')))->toBe([
            'venta_id', 'total', 'forma_de_pago', 'estado_pago', 'qr_payload', 'qr_expira_at', 'cash_tendered',
            'change_given', 'vendida_at', 'lineas',
        ])
        ->and($r->json('data.lineas.1'))->toMatchArray(['sale_unit' => 'libra', 'pedido_por' => 'cantidad', 'cantidad' => 0.5]);

    $venta = DB::table('sales')->where('id', $r->json('data.venta_id'))->first();
    expect($venta->channel)->toBe('pos')->and($venta->status)->toBe('completed')
        ->and($venta->fulfillment_type)->toBe('immediate')
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(8.0)
        ->and((float) Surtido::saldo($queso)->on_hand)->toBe(2750.0)
        ->and(DB::table('cash_register_movements')->where('cash_register_session_id', $venta->cash_register_session_id)->sum('amount_delta'))
        ->toEqual(11500);

    // La segunda del día va al mismo turno; la del día siguiente cierra ese sin arqueo y abre otro.
    $otra = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'transferencia',
    ])->assertCreated();
    expect(DB::table('sales')->where('id', $otra->json('data.venta_id'))->value('cash_register_session_id'))
        ->toBe($venta->cash_register_session_id)
        ->and(DB::table('cash_registers')->where('business_id', $negocio->id)->count())->toBe(1);

    Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'America/Bogota'));
    $manana = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]],
    ])->assertCreated();
    $turno = DB::table('sales')->where('id', $manana->json('data.venta_id'))->value('cash_register_session_id');

    expect($turno)->not->toBe($venta->cash_register_session_id)
        ->and(DB::table('cash_register_sessions')->where('id', $venta->cash_register_session_id)->value('closed_at'))->not->toBeNull()
        ->and(DB::table('cash_register_closures')->where('cash_register_session_id', $venta->cash_register_session_id)->value('expected_amount'))
        ->toBe('11500.00')
        ->and(DB::table('cash_register_sessions')->where('business_id', $negocio->id)->count())->toBe(2);

    $this->getJson('/v1/negocio/ventas-mostrador?fecha=2026-12-02')->assertOk()
        ->assertJsonPath('data.total', 15000)->assertJsonCount(2, 'data.ventas');
});

it('el mostrador no vende más de lo registrado ni cobra por QR mientras no pase el módulo de pagos', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 1);
    Sanctum::actingAs($dueno);

    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]]])
        ->assertStatus(422);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'qr',
    ])->assertStatus(422);

    expect(DB::table('sales')->where('business_id', $negocio->id)->count())->toBe(0)
        ->and((float) Surtido::saldo($arroz)->on_hand)->toBe(1.0);
});
