<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Tests\V3\Ventas\Pedidos;

// Los avisos de antes de AvisosAtendidos no tenían estado y seguían en «Pendientes» para siempre.
function comoAntes(int $pedido): void
{
    DB::table('notifications')->where('data->order_id', (string) $pedido)
        ->update(['is_read' => false, 'attended_at' => null, 'attended_as' => null]);
}

function estadoDelAviso(int $pedido, string $tipo): object
{
    return DB::table('notifications')->where('type', $tipo)->where('data->order_id', (string) $pedido)->first(['is_read', 'attended_as']);
}

it('el aviso viejo de un pedido ya entregado pasa a atendido; el de uno abierto no', function () {
    $e = Pedidos::armar();
    $entregado = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');
    $e->mover($e->dueno, $entregado, 2)->assertOk();
    $e->mover($e->dueno, $entregado, 4, ['pin' => PinDeEntrega::de($entregado)])->assertOk();
    $abierto = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    comoAntes($entregado);
    comoAntes($abierto);

    (require base_path('database/migrations_v3/2027_01_27_100000_avisos_viejos_atendidos.php'))->up();

    expect(estadoDelAviso($entregado, 'pedido_nuevo'))->toEqual((object) ['is_read' => true, 'attended_as' => 'entregado'])
        ->and(estadoDelAviso($entregado, 'pedido_entregado')->attended_as)->toBeNull()
        ->and(estadoDelAviso($abierto, 'pedido_nuevo'))->toEqual((object) ['is_read' => false, 'attended_as' => null]);
});
