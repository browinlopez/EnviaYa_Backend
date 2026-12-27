<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;

it('al guardar el cuadre se cierra la caja del Mostrador con lo contado', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 18:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]],
        'forma_de_pago' => 'efectivo'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $turno = (int) $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', true)->json('data.turno_id');

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 6500, 'nota' => 'Di mal un vuelto'])->assertCreated()
        ->assertJsonPath('diferencia', -500)->assertJsonPath('caja_cerrada', true)->assertJsonMissingPath('caja_aviso');

    $cierre = DB::table('cash_register_closures')->where('cash_register_session_id', $turno)->first();
    expect((float) $cierre->expected_amount)->toBe(7000.0)->and((float) $cierre->counted_amount)->toBe(6500.0)
        ->and($cierre->notes)->toBe('Di mal un vuelto');
    $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', false)
        ->assertJsonPath('data.ultimo_cierre.diferencia', -500)->assertJsonPath('data.ultimo_cierre.contada', true);

    // Sin caja abierta, contar otra vez guarda el cuadre y no cierra nada.
    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000])->assertCreated()
        ->assertJsonPath('caja_cerrada', false)->assertJsonMissingPath('caja_aviso');
});

it('con una venta esperando el pago el cuadre se guarda y la caja sigue abierta', function () {
    Carbon::setTestNow(Carbon::parse('2027-01-05 18:00:00', 'America/Bogota'));
    Bold::falso();
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 2]],
        'forma_de_pago' => 'efectivo'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    Bold::$estado = 'PROCESSING';
    $this->postJson('/v1/negocio/ventas-mostrador', ['lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'qr'], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()
        ->assertJsonPath('data.estado_pago', 'esperando');

    $this->postJson('/v1/negocio/cierre-del-dia/cuadre', ['contado' => 7000])->assertCreated()
        ->assertJsonPath('caja_cerrada', false)
        ->assertJsonPath('caja_aviso', 'La caja del Mostrador sigue abierta: hay ventas esperando el pago.');

    expect(DB::table('cash_day_counts')->where('business_id', $negocio->id)->count())->toBe(1);
    $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', true);
});
