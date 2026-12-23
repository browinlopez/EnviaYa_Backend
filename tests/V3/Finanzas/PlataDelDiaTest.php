<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

beforeEach(function () {
    Ajustes::olvidar();
    Ajustes::guardar(['operacion.bono_bienvenida_activo' => false], null);
});

// Un pedido en efectivo con domicilio, otro recogido y una venta de mostrador, todos de hoy.
/** @return array{0: Pedidos, 1: array<string, float>} */
function diaDePlata(): array
{
    $e = Pedidos::armar();
    $domicilio = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $domicilio, 2)->assertOk();
    $e->mover($e->dueno, $domicilio, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $domicilio, 4, ['pin' => PinDeEntrega::de($domicilio)])->assertOk();
    $recogido = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $recogido, 2)->assertOk();
    $e->mover($e->dueno, $recogido, 4, ['pin' => PinDeEntrega::de($recogido)])->assertOk();
    Sanctum::actingAs($e->dueno);
    test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

    return [$e, [
        'cobrado_app' => (float) DB::table('sales')->whereIn('id', [$domicilio, $recogido])->sum('total'),
    ]];
}

it('el resumen por día da la misma venta que el Cierre, con lo cobrado y por forma de pago', function () {
    [$e, $plata] = diaDePlata();
    $hoy = now()->toDateString();
    Sanctum::actingAs($e->dueno);

    $cierre = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    $r = $this->getJson("/v1/negocio/resumen-por-dia?desde={$hoy}&hasta={$hoy}")->assertOk()->json();

    expect($r['dias'])->toHaveCount(1)
        ->and($r['dias'][0]['fecha'])->toBe($hoy)
        ->and((float) $r['totales']['vendido'])->toBe((float) $cierre['ventas'])
        ->and((float) $r['totales']['vendido'])->toBe(14000.0)
        ->and((float) $r['totales']['cobrado'])->toBe($plata['cobrado_app'] + 3500)
        ->and($r['totales']['pedidos'])->toBe($cierre['pedidos_entregados'])
        ->and($r['totales']['ventas_mostrador'])->toBe(1)
        ->and(array_keys($r['totales']['por_forma']))->toBe(['efectivo', 'qr', 'en_linea', 'fiado', 'transferencia'])
        ->and((float) array_sum($r['totales']['por_forma']))->toBe((float) $r['totales']['cobrado'])
        ->and($r['dias'][0]['vendido'])->toBe($r['totales']['vendido']);
});

it('el historial suma «Vendido» y «Cobrado» con los filtros de estado y de pago', function () {
    [$e, $plata] = diaDePlata();
    Sanctum::actingAs($e->dueno);

    $todos = $this->getJson('/v1/negocio/pedidos/historial')->assertOk()->json('totales');
    $fiado = $this->getJson('/v1/negocio/pedidos/historial?pago=fiado')->assertOk()->json('totales');
    $cancelados = $this->getJson('/v1/negocio/pedidos/historial?estado=cancelados')->assertOk()->json('totales');

    expect((float) $todos['vendido'])->toBe(14000.0)
        ->and((float) $todos['vendido_app'])->toBe(10500.0)
        ->and((float) $todos['cobrado'])->toBe($plata['cobrado_app'] + 3500)
        ->and((float) $todos['por_forma']['efectivo'])->toBe($plata['cobrado_app'] + 3500)
        // Antes el filtro movía la tabla y «Vendido» seguía en 14.000.
        ->and((float) $fiado['vendido'])->toBe(0.0)
        ->and((float) $cancelados['vendido'])->toBe(0.0)
        ->and((float) $cancelados['cobrado'])->toBe(0.0)
        // Los conteos siguen siendo del periodo.
        ->and($fiado['pedidos'])->toBe($todos['pedidos']);
});

it('el tablero de pedidos trae los totales de lo entregado con la misma regla', function () {
    [$e, $plata] = diaDePlata();
    Sanctum::actingAs($e->dueno);

    $this->postJson('/v1/orders/business', ['business_id' => $e->negocio->id])->assertOk()
        ->assertJsonPath('totales.entregados', 2)
        ->assertJsonPath('totales.vendido', 10500)
        ->assertJsonPath('totales.cobrado', (int) $plata['cobrado_app']);
});
