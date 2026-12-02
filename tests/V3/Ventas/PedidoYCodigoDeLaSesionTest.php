<?php

declare(strict_types=1);

use App\Models\User\UserAddress;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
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
