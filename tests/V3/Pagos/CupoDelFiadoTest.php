<?php

declare(strict_types=1);

use App\Models\Business\BusinessUserAffiliation;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function tiendaQueFia(?int $tope = 60000): Pedidos
{
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['credit_debt_cap' => $tope]);
    Sanctum::actingAs($e->dueno);

    return $e;
}

function afiliado(Pedidos $e, $usuario): void
{
    BusinessUserAffiliation::create(['business_id' => $e->negocio->id, 'user_id' => $usuario->getKey()]);
}

it('no se le da cupo a quien no está afiliado a la tienda', function () {
    $e = tiendaQueFia();

    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 10000])->assertStatus(422)
        ->assertJsonPath('message', 'Solo puedes dar crédito a clientes afiliados a tu negocio.');

    expect(DB::table('store_credits')->where('business_id', $e->negocio->id)->count())->toBe(0);
});

it('la suma de cupos no pasa el tope de la tienda', function () {
    $e = tiendaQueFia(60000);
    $otro = Personas::con(1);
    afiliado($e, $e->vecino);
    afiliado($e, $otro);

    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 40000])->assertOk();
    $this->putJson('/v1/negocio/creditos/'.$otro->getKey(), ['credit_limit' => 30000])->assertStatus(422)
        ->assertJsonPath('message', 'Tu tope para dar crédito es $60.000 y ya asignaste $40.000 a otros clientes: a este le puedes dar hasta $20.000.');
    $this->putJson('/v1/negocio/creditos/'.$otro->getKey(), ['credit_limit' => 20000])->assertOk();

    expect((float) DB::table('store_credits')->where('business_id', $e->negocio->id)->sum('credit_limit'))->toBe(60000.0);
});

it('sin tope la tienda no puede dar crédito', function () {
    $e = tiendaQueFia(null);
    afiliado($e, $e->vecino);

    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 10000])->assertStatus(422);
});

it('sin afiliación no se compra a crédito aunque tenga cupo', function () {
    $e = tiendaQueFia();
    afiliado($e, $e->vecino);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 20000])->assertOk();
    BusinessUserAffiliation::where('business_id', $e->negocio->id)->where('user_id', $e->vecino->getKey())->delete();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['methods_id' => 7, 'pickup' => true, 'address_id' => null])
        ->assertStatus(422)->assertJsonPath('message', 'Para pagar con crédito tienes que estar afiliado a este negocio.');

    expect(DB::table('sales')->where('business_id', $e->negocio->id)->where('channel', '<>', 'pos')->count())->toBe(0);
});

it('el pedido a crédito entregado a domicilio no le deja deuda de efectivo al domiciliario', function () {
    $e = tiendaQueFia();
    afiliado($e, $e->vecino);
    $this->putJson('/v1/negocio/creditos/'.$e->vecino->getKey(), ['credit_limit' => 50000])->assertOk();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)], ['methods_id' => 7])->assertCreated()->json('order.order_id');

    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    expect(DB::table('cash_movements')->where('sale_id', $id)->count())->toBe(0)
        ->and((float) DB::table('v_courier_cash_balances')->where('courier_id', Flota::domiId($e->domi))->value('balance'))
        ->toBe(0.0);
});
