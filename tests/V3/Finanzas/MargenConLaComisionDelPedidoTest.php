<?php

declare(strict_types=1);

use App\Services\Ajustes;
use App\Services\CuentaDelNegocio;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

beforeEach(fn () => Bold::falso());

function pedidoEntregado(Pedidos $e): int
{
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    return $id;
}

function ventaQrCobrada(Pedidos $e): int
{
    Sanctum::actingAs($e->dueno);
    $id = (int) test()->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 1]],
        'forma_de_pago' => 'qr',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    Bold::$estado = 'APPROVED';
    test()->getJson("/v1/negocio/ventas-mostrador/{$id}/pago")->assertOk();

    return $id;
}

function margenDelPanel(int $negocio): array
{
    Sanctum::actingAs(Personas::con(4));

    return test()->getJson("/v1/admin/businesses/{$negocio}/finanzas")->assertOk()->json('margen');
}

it('subir la tasa después no cambia la comisión de los pedidos ya vendidos', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    $ids = [pedidoEntregado($e), pedidoEntregado($e)];
    $congelada = round((float) DB::table('sales')->whereIn('id', $ids)->sum('platform_fee'), 2);
    $antes = margenDelPanel((int) $e->negocio->id);

    Ajustes::guardar(['operacion.comision_plataforma' => 0.10], null);
    $despues = margenDelPanel((int) $e->negocio->id);

    expect($congelada)->toBeGreaterThan(0.0)
        ->and((float) $antes['comision_plataforma'])->toBe($congelada)
        ->and((float) $despues['comision_plataforma'])->toBe($congelada)
        ->and((float) $despues['comision_plataforma'])->not->toBe(round((float) $despues['ventas'] * 0.10, 2))
        ->and((float) $despues['tasa_comision'])->toBe(0.10);
});

it('el panel de administración y «cuánto te queda» dan la misma comisión, con el QR del mostrador', function () {
    Ajustes::guardar(['operacion.comision_plataforma' => 0.03], null);
    $e = Pedidos::armar();
    $pedido = pedidoEntregado($e);
    $qr = ventaQrCobrada($e);
    Ajustes::guardar(['operacion.comision_plataforma' => 0.08], null);

    $negocio = (int) $e->negocio->id;
    $admin = (float) margenDelPanel($negocio)['comision_plataforma'];
    $tendero = (float) app(CuentaDelNegocio::class)->entre($negocio, now(), now())['comision'];
    $pasarela = (float) DB::table('payments')->where('sale_id', $qr)->where('status', 'succeeded')->value('gateway_fee');

    expect($pasarela)->toBeGreaterThan(0.0)
        ->and($admin)->toBe($tendero)
        // La comisión de Bold la paga VeciPa'Ya: cuenta solo la de la plataforma, congelada en cada venta.
        ->and($admin)->toBe(round((float) DB::table('sales')->whereIn('id', [$pedido, $qr])->sum('platform_fee'), 2))
        ->and((float) DB::table('sales')->where('id', $qr)->value('platform_fee'))->toBe(105.0);
});
