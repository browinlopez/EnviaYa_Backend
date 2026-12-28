<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Devoluciones\Devoluciones;
use Tests\V3\Ventas\Pedidos;

// El Mostrador no fía, pero hay ventas así en la base: un fiado puesto como del Mostrador.
function ventaDelMostradorAFiado(Pedidos $e, int $arroces): int
{
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 100000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, $arroces)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    // El turno de caja que exige una venta del Mostrador sale de una venta de verdad.
    $turno = DB::table('sales')->where('id', Devoluciones::delMostrador($e, 1))->value('cash_register_session_id');
    DB::table('sales')->where('id', $id)->update([
        'channel' => 'pos', 'cash_register_session_id' => $turno, 'created_by' => $e->dueno->getKey(),
    ]);
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    return $id;
}

function deudaDelVecino(Pedidos $e): float
{
    return (float) DB::table('v_store_credit_balances')->where('business_id', $e->negocio->id)
        ->where('user_id', $e->vecino->getKey())->value('balance');
}

it('una venta del Mostrador pagada con fiado se devuelve rebajando la deuda', function () {
    $e = Pedidos::armar();
    $venta = ventaDelMostradorAFiado($e, 2);
    expect(deudaDelVecino($e))->toBe(7000.0);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/ventas-mostrador/{$venta}/devolvible")->assertOk()
        ->assertJsonPath('data.destinos', ['medio_original'])->assertJsonPath('data.destino_por_defecto', 'medio_original');

    // Efectivo no aplica: la plata nunca entró a la caja. Es un 422 claro, no un 500.
    Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere', 'destino' => 'efectivo',
    ])->assertStatus(422)->assertJsonPath('message', 'Pagó con fiado: lo devuelto se le baja de lo que debe.');

    $r = Devoluciones::devolver($e, 'ventas-mostrador', $venta, [
        'lineas' => [['linea_id' => Devoluciones::linea($venta), 'cantidad' => 1]], 'motivo' => 'no_lo_quiere',
    ])->assertCreated()->assertJsonPath('data.como_va', 'rebajada_del_fiado')->assertJsonPath('data.estado', 'hecha');

    expect(deudaDelVecino($e))->toBe(3500.0)
        ->and(DB::table('returns')->where('id', $r->json('data.devolucion_id'))->value('status'))->toBe('completed')
        // De la caja no sale nada: la plata nunca entró a ella.
        ->and(DB::table('cash_register_movements')->whereIn('refund_id', DB::table('payment_refunds')
            ->where('return_id', $r->json('data.devolucion_id'))->pluck('id'))->count())->toBe(0);
});
