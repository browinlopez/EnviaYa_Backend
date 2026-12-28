<?php

declare(strict_types=1);

namespace Tests\V3\Devoluciones;

use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// Ventas ya cobradas para devolver: del Mostrador y pedidos entregados, en efectivo o con tarjeta.
final class Devoluciones
{
    public static function delMostrador(Pedidos $e, int $cuantas, string $forma = 'efectivo'): int
    {
        Sanctum::actingAs($e->dueno);

        return (int) test()->postJson('/v1/negocio/ventas-mostrador', [
            'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => $cuantas]], 'forma_de_pago' => $forma,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.venta_id');
    }

    // Recogido en la tienda: sin domicilio, así lo cobrado es solo el arroz.
    public static function pedidoEntregado(Pedidos $e, int $cuantas, bool $conTarjeta = false): int
    {
        $extra = ['pickup' => true, 'address_id' => null] + ($conTarjeta ? ['methods_id' => 2, 'payment_method' => ['token' => 'tok']] : []);
        $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $cuantas)], $extra)->assertCreated()->json('order.order_id');

        if ($conTarjeta) {
            Bold::avisar(Bold::referencia($id))->assertOk();
        }

        $e->mover($e->dueno, $id, 2)->assertOk();
        $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

        return $id;
    }

    public static function linea(int $venta): int
    {
        return (int) DB::table('sale_items')->where('sale_id', $venta)->orderBy('id')->value('id');
    }

    /** @param array<string, mixed> $cuerpo */
    public static function devolver(Pedidos $e, string $donde, int $venta, array $cuerpo): TestResponse
    {
        Sanctum::actingAs($e->dueno);

        return test()->postJson("/v1/negocio/{$donde}/{$venta}/devolucion", $cuerpo, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    /** @param array<string, mixed> $cuerpo */
    public static function cambiar(Pedidos $e, string $donde, int $venta, array $cuerpo): TestResponse
    {
        Sanctum::actingAs($e->dueno);

        return test()->postJson("/v1/negocio/{$donde}/{$venta}/cambio", $cuerpo, ['Idempotency-Key' => (string) Str::uuid()]);
    }

    public static function caja(int $venta): float
    {
        $turno = DB::table('sales')->where('id', $venta)->value('cash_register_session_id');

        return round((float) DB::table('cash_register_movements')->where('cash_register_session_id', $turno)->sum('amount_delta'), 2);
    }
}
