<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el pedido se lee con la fila bajo llave y dentro de la transacción que lo escribe', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);
    $nivelPrevio = DB::transactionLevel();
    $lecturas = [];
    DB::listen(function ($q) use (&$lecturas) {
        $sql = strtolower($q->sql);
        if (str_contains($sql, 'for update') && preg_match('/from "?sales"?\b/', $sql) === 1) {
            $lecturas[] = DB::transactionLevel();
        }
    });

    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();

    expect($lecturas)->not->toBeEmpty()
        ->and(min($lecturas))->toBeGreaterThan($nivelPrevio)
        ->and(DB::transactionLevel())->toBe($nivelPrevio);
});

it('si dos domiciliarios toman el mismo pedido, el segundo no se lo queda', function () {
    $e = Pedidos::armar();
    $otro = Flota::otroDomi($e->negocio);
    $id = Flota::aceptado($e);

    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $r = $e->mover($otro, $id, 3, ['user_id' => $otro->getKey()]);

    expect($r->status())->not->toBe(200)
        ->and(OrdersSales::find($id)->domiciliary_id)->toBe(Flota::domiId($e->domi))
        ->and(DB::table('delivery_assignments')->where('sale_id', $id)->count())->toBe(1);
});

it('entregar deja el estado y el cobro juntos', function () {
    $e = Pedidos::armar();
    $id = Flota::aceptado($e);
    $e->mover($e->domi, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();

    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk()->assertJsonPath('order.state', 4);

    expect(Pedidos::enLaV3($id)->fulfillment)->toBe('fulfilled')
        ->and(DB::table('payments')->where('sale_id', $id)->value('status'))->toBe('succeeded');
});
