<?php

declare(strict_types=1);

use App\Models\User\UserAddress;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// El `user_id` del cuerpo pedía a nombre de otro, y el código del mostrador no tenía tope.

it('no deja pedir a nombre de otro comprador ni con su dirección, y no crea nada', function () {
    $e = Pedidos::armar();
    $otro = Personas::con(1);
    $suya = UserAddress::create(['user_id' => $otro->getKey(), 'address' => 'Calle ajena # 9-9', 'state' => 1]);
    $antes = DB::table('sales')->count();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['user_id' => $otro->getKey(), 'address_id' => $suya->id])
        ->assertForbidden()->assertJsonPath('message', 'Esa cuenta no es tuya.');
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['address_id' => $suya->id])->assertNotFound();

    expect(DB::table('sales')->count())->toBe($antes);
    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated();
});

it('el código para recoger se bloquea a los cinco fallos y la salida es cancelar', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $pin = PinDeEntrega::de($id);
    $malo = str_pad((string) (((int) $pin + 1) % 1000), 3, '0', STR_PAD_LEFT);

    foreach (range(1, 5) as $_) {
        $e->mover($e->dueno, $id, 4, ['pin' => $malo])->assertStatus(422)->assertJsonPath('reason', 'pin_incorrecto');
    }
    $e->mover($e->dueno, $id, 4, ['pin' => $pin])->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');

    expect(Pedidos::enLaV3($id)->status)->not->toBe('completed')
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('pin_attempts'))->toBe(5);

    Sanctum::actingAs($e->dueno);
    $this->getJson("/v1/negocio/pedidos/{$id}/pin")->assertOk()
        ->assertJsonPath('data.bloqueado', true)->assertJsonPath('data.pin', null);
    $this->putJson("/v1/negocio/pedidos/{$id}/cancelar", ['motivo' => 'Código para recoger bloqueado'])->assertOk();
});

it('el rechazo no gasta la clave de idempotencia y el pedido propio sigue entrando', function () {
    $e = Pedidos::armar();
    $otro = Personas::con(1);
    $clave = ['Idempotency-Key' => (string) Str::uuid()];
    $lineas = [Pedidos::unidades($e->arroz->product_id, 1)];

    $e->pedir($lineas, ['user_id' => $otro->getKey()], $clave)->assertForbidden();
    $id = (int) $e->pedir($lineas, [], $clave)->assertCreated()->json('order.order_id');

    $comprador = DB::table('sales as s')->join('buyers as b', 'b.id', '=', 's.buyer_id')->where('s.id', $id)->value('b.user_id');
    expect($comprador)->toBe($e->vecino->getKey());
});

it('el equipo interno conserva su alcance y pide a nombre del vecino', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $this->postJson('/v1/orders/orders', [
        'user_id' => $e->vecino->getKey(), 'busines_id' => $e->negocio->id, 'address_id' => $e->direccion->id,
        'methods_id' => 1, 'products' => [Pedidos::unidades($e->arroz->product_id, 1)],
    ])->assertCreated();
});

it('antes del tope el código correcto entrega en el mostrador', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $pin = PinDeEntrega::de($id);
    $malo = str_pad((string) (((int) $pin + 1) % 1000), 3, '0', STR_PAD_LEFT);

    foreach (range(1, 4) as $_) {
        $e->mover($e->dueno, $id, 4, ['pin' => $malo])->assertStatus(422);
    }
    $e->mover($e->dueno, $id, 4, ['pin' => $pin])->assertOk();

    expect(Pedidos::enLaV3($id)->status)->toBe('completed');
});

it('en la puerta el domiciliario también queda bloqueado a los cinco fallos', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    DB::table('sale_fulfillments')->where('sale_id', $id)->update(['pin_attempts' => 5]);

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])
        ->assertStatus(423)->assertJsonPath('reason', 'pin_bloqueado');
    expect(Pedidos::enLaV3($id)->status)->toBe('confirmed');
});
