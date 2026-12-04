<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use Illuminate\Contracts\Broadcasting\Factory;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

function pedidoNuevo(Pedidos $e): int
{
    return (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
}

it('un desconocido no acepta el pedido de una tienda, ni el comprador lo acepta por ella', function () {
    $e = Pedidos::armar();
    $id = pedidoNuevo($e);

    $e->mover(Personas::con(1), $id, 2)->assertForbidden();
    $e->mover($e->vecino, $id, 2)->assertForbidden();

    expect(Pedidos::enLaV3($id)->status)->toBe('pending');
    $e->mover($e->dueno, $id, 2)->assertOk();
});

it('nadie le carga un pedido a otro domiciliario; ni un desconocido ni otro domiciliario', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::aceptado($e);

    $e->mover(Personas::con(1), $id, 3, ['user_id' => $e->domi->getKey()])->assertForbidden();
    $e->mover($otro, $id, 3, ['user_id' => $e->domi->getKey()])->assertForbidden();

    expect(Pedidos::enLaV3($id)->fulfillment)->not->toBe('in_transit')
        ->and(OrdersSales::find($id)->domiciliary_id)->toBeNull();
});

it('el canal en vivo de la tienda es de su dueño y sus domiciliarios; la torre, solo del dueño', function () {
    config(['broadcasting.default' => 'reverb']);
    app(Factory::class)->forgetDrivers();
    require base_path('routes/channels.php');
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $tienda = 'private-business.'.$e->negocio->id;
    $torre = 'private-negocio.'.$e->negocio->id.'.torre';
    $casos = [
        [$e->dueno, $tienda, 200], [$e->domi, $tienda, 200], [Personas::con(1), $tienda, 403],
        [$otra->domi, $tienda, 403], [$otra->dueno, $tienda, 403], [$e->vecino, $tienda, 403],
        [$e->dueno, $torre, 200], [$e->domi, $torre, 403], [$otra->dueno, $torre, 403],
    ];

    foreach ($casos as [$quien, $canal, $estado]) {
        Sanctum::actingAs($quien);
        $this->postJson('/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => $canal])->assertStatus($estado);
    }
});
