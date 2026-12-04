<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Pagos\Bold;
use Tests\V3\Ventas\Pedidos;

// ADR-005 hecho 3: pesar no cambia lo que paga el vecino; lo ya cobrado alcanza para entregar.
beforeEach(fn () => Bold::falso());

function pedidoPrepagadoAlPeso(Pedidos $e, int $productoId, float $pedido, string $medio): int
{
    $linea = [['product_id' => $productoId, 'amount' => 1, 'pedido_por' => 'cantidad', 'requested_qty' => $pedido]];

    if ($medio === 'tarjeta') {
        $id = (int) $e->pedir($linea, ['methods_id' => 2, 'payment_method' => ['token' => 'tok-prueba']])
            ->assertCreated()->json('order.order_id');
        Bold::avisar(Bold::referencia($id))->assertOk()->assertJsonPath('resultado', 'cobrado');

        return $id;
    }

    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => 1000000]);
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $e->vecino->getKey()]);
    Sanctum::actingAs($e->dueno);
    test()->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 500000])->assertOk();

    return (int) $e->pedir($linea, ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
}

it('pesar un pedido ya cobrado no mueve el total y se entrega', function (string $unidad, float $precio, float $pedido, float $pesado, string $medio) {
    $e = Pedidos::armar();
    $oferta = $unidad === 'libra' ? $e->queso : Surtido::oferta($e->negocio, $precio, 20, ['sale_unit' => 'kg']);
    $id = pedidoPrepagadoAlPeso($e, (int) $oferta->product_id, $pedido, $medio);
    $antes = (float) DB::table('sales')->where('id', $id)->value('total');
    $cobrado = (float) DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->value('amount');

    $e->mover($e->dueno, $id, 2)->assertOk();
    $linea = DB::table('sale_items')->where('sale_id', $id)->first();
    Sanctum::actingAs($e->dueno);
    $this->putJson('/v1/negocio/pedidos/pesaje', ['order_id' => $id, 'lineas' => [['orderDet_id' => $linea->id, 'qty_final' => $pesado]]])
        ->assertOk();

    expect((float) DB::table('sales')->where('id', $id)->value('total'))->toBe($antes)->and($cobrado)->toBe($antes);

    if ($medio === 'tarjeta') {
        $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
        $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);
    } else {
        $e->mover($e->dueno, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);
    }

    expect(DB::table('payments')->where('sale_id', $id)->where('status', 'succeeded')->count())->toBe(1);
})->with([
    'libra con tarjeta' => ['libra', 9000, 1.5, 1.43, 'tarjeta'],
    'libra fiada' => ['libra', 9000, 1.5, 1.43, 'fiado'],
    'kilo con tarjeta' => ['kg', 12990, 0.4, 0.383, 'tarjeta'],
    'kilo fiado' => ['kg', 12990, 0.4, 0.383, 'fiado'],
]);
