<?php

declare(strict_types=1);

use App\Models\Area;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// El aviso de Bold no llegó y el cliente cerró la app: el panel pregunta sin esperar el barrido.
beforeEach(fn () => Bold::falso());

function pagoDeLaVenta(int $venta): int
{
    return (int) DB::table('payments')->where('sale_id', $venta)->value('id');
}

function consultarABold(int $pago): TestResponse
{
    return test()->postJson("/v1/admin/payments/{$pago}/consultar-bold", [], ['Idempotency-Key' => (string) Str::uuid()]);
}

it('si Bold cobró, el pedido sale del borrador y le aparece a la tienda', function () {
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');
    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('draft');

    Sanctum::actingAs(Personas::con(4));
    consultarABold(pagoDeLaVenta($venta))->assertOk()->assertJsonPath('resultado', 'en_curso');
    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('draft');

    Bold::$estado = 'APPROVED';
    consultarABold(pagoDeLaVenta($venta))->assertOk()->assertJsonPath('resultado', 'cobrado')->assertJsonPath('bold', 'APPROVED');
    expect(DB::table('sales')->where('id', $venta)->value('status'))->toBe('pending')
        ->and(DB::table('payments')->where('sale_id', $venta)->value('status'))->toBe('succeeded');

    // Repetirlo no vuelve a cobrar ni cambia nada.
    consultarABold(pagoDeLaVenta($venta))->assertOk()->assertJsonPath('resultado', 'cobrado');
});

it('solo quien gestiona pagos puede consultarlo, y el efectivo no pasa por Bold', function () {
    $e = Pedidos::armar();
    Bold::$estado = 'PROCESSING';
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 5])
        ->assertCreated()->json('order.order_id');

    Sanctum::actingAs(Personas::con(4, ['nivel' => Area::NIVEL_CONSULTA]));
    consultarABold(pagoDeLaVenta($venta))->assertForbidden();

    $efectivo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 1])
        ->assertCreated()->json('order.order_id');
    Sanctum::actingAs(Personas::con(4));
    consultarABold(pagoDeLaVenta($efectivo))->assertStatus(409);
});
