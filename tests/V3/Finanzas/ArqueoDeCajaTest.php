<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Pagos\Bold;

function ventaEnEfectivo(int $productoId, int $cuantos): int
{
    return (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $productoId, 'amount' => $cuantos]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
}

function cerrarCaja(float $contado, ?string $notas = null): TestResponse
{
    return test()->postJson('/v1/negocio/caja/cerrar', array_filter(['contado' => $contado, 'notas' => $notas], fn ($v) => $v !== null),
        ['Idempotency-Key' => (string) Str::uuid()]);
}

it('el dueño ve cuánto debería haber, cuenta, y la diferencia queda guardada', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);

    $this->getJson('/v1/negocio/caja')->assertOk()->assertJsonPath('data.abierta', false)
        ->assertJsonPath('data.ultimo_cierre', null);
    cerrarCaja(0)->assertStatus(422)
        ->assertJsonPath('message', 'No hay caja abierta: se abre sola con la primera venta de mostrador.');

    ventaEnEfectivo($arroz->product_id, 2);
    ventaEnEfectivo($arroz->product_id, 1);
    // Con QR no entra a la caja: el arqueo cuenta solo el efectivo.
    Bold::falso();
    $qr = $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    $this->getJson("/v1/negocio/ventas-mostrador/{$qr}/pago")->assertOk()->assertJsonPath('data.estado_pago', 'pagada');

    $estado = $this->getJson('/v1/negocio/caja')->assertOk()->assertJsonPath('data.abierta', true)
        ->assertJsonPath('data.ventas_en_efectivo', 2);
    expect((float) $estado->json('data.efectivo_esperado'))->toBe(10500.0);

    $cierre = cerrarCaja(10000, 'Faltó un billete')->assertOk()->assertJsonPath('message', 'Caja cerrada.');
    expect($cierre->json('data'))->toEqual(['turno_id' => $estado->json('data.turno_id'), 'esperado' => 10500,
        'contado' => 10000, 'diferencia' => -500]);

    $turno = (int) $estado->json('data.turno_id');
    $saldo = DB::table('v_cash_session_balances')->where('session_id', $turno)->first();
    expect($saldo->closed_at)->not->toBeNull()->and((float) $saldo->difference)->toBe(-500.0)
        ->and(DB::table('cash_register_sessions')->where('id', $turno)->value('closed_by'))->toBe($dueno->getKey());
    $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', false)
        ->assertJsonPath('data.ultimo_cierre.contada', true)->assertJsonPath('data.ultimo_cierre.diferencia', -500);

    // Cerrada, no se vuelve a contar; la siguiente venta abre otro turno.
    cerrarCaja(10500)->assertStatus(422);
    ventaEnEfectivo($arroz->product_id, 1);
    $nuevo = (int) $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', true)->json('data.turno_id');
    expect($nuevo)->not->toBe($turno);
});

it('si nadie cuenta, el turno de ayer se sigue cerrando solo y queda marcado sin arqueo', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    Sanctum::actingAs($dueno);
    ventaEnEfectivo($arroz->product_id, 1);

    Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'America/Bogota'));
    ventaEnEfectivo($arroz->product_id, 1);

    $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', true)
        ->assertJsonPath('data.ultimo_cierre.contada', false)->assertJsonPath('data.ultimo_cierre.esperado', 3500)
        ->assertJsonPath('data.ultimo_cierre.diferencia', 0);
});

it('cada tienda ve y cierra solo su caja', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-02 10:00:00', 'America/Bogota'));
    [$dueno, $negocio] = Tiendas::conDueno();
    $arroz = Surtido::oferta($negocio, 3500, 10);
    [$otro] = Tiendas::conDueno();
    Sanctum::actingAs($dueno);
    ventaEnEfectivo($arroz->product_id, 1);

    Sanctum::actingAs($otro);
    $this->getJson('/v1/negocio/caja')->assertOk()->assertJsonPath('data.abierta', false);
    cerrarCaja(0)->assertStatus(422);

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/caja')->assertJsonPath('data.abierta', true);
});
