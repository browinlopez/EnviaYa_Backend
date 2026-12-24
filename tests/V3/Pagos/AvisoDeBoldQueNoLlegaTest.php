<?php

declare(strict_types=1);

use App\Services\Alertas\RevisionesDeLaOperacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Bold cobró sin que llegara su aviso: el equipo se entera por correo y en Pagos del panel.
beforeEach(fn () => Bold::falso());

function cobradoSinAviso(Pedidos $e): int
{
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    Bold::$estado = 'APPROVED';
    $pago = (int) DB::table('payments')->where('sale_id', $venta)->value('id');
    Sanctum::actingAs(Personas::con(4));
    test()->postJson("/v1/admin/payments/{$pago}/consultar-bold", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertOk()->assertJsonPath('resultado', 'cobrado');

    return $venta;
}

it('con varios cobros y ningún aviso, el panel y la alerta dicen que el aviso no llega', function () {
    config(['services.bold.api_key' => 'llave-de-prueba']);
    $e = Pedidos::armar();
    cobradoSinAviso($e);
    cobradoSinAviso($e);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/payments/aviso-bold')->assertOk()
        ->assertJsonPath('data.sano', false)->assertJsonPath('data.cobros', 2)
        ->assertJsonPath('data.avisos', 0)->assertJsonPath('data.ultimo_aviso', null);

    $hallazgo = app(RevisionesDeLaOperacion::class)->avisoDeBold();
    expect($hallazgo?->titulo)->toBe('El aviso de pago de Bold no está llegando')
        ->and($hallazgo?->quePaso)->toContain('nunca ha llegado uno');
});

it('un solo cobro sin aviso no alarma, y con avisos llegando está sano', function () {
    config(['services.bold.api_key' => 'llave-de-prueba']);
    $e = Pedidos::armar();
    cobradoSinAviso($e);
    expect(app(RevisionesDeLaOperacion::class)->avisoDeBold())->toBeNull();

    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    Bold::$estado = 'APPROVED';
    Bold::avisar(Bold::referencia($venta))->assertOk();

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/payments/aviso-bold')->assertOk()
        ->assertJsonPath('data.sano', true)->assertJsonPath('data.avisos', 1);
    expect(app(RevisionesDeLaOperacion::class)->avisoDeBold())->toBeNull();
});

it('quien no tiene el módulo de pagos no ve el estado del aviso', function () {
    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/admin/payments/aviso-bold')->assertForbidden();
});
