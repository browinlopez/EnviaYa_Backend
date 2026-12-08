<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\ExistenciasDelPedido;
use App\Services\Inventario\InventarioV3;
use Illuminate\Support\Facades\DB;
use Tests\V3\Ventas\Pedidos;

// El lote que se venció entre el pedido y la entrega no frena la entrega (ADR-005, excepción).
it('si el lote apartado se vence antes de entregar, se descuenta del saldo suelto', function () {
    $e = Pedidos::armar();
    app(InventarioV3::class)->fijarVencimiento($e->arroz, now()->addDays(5)->toDateString(), null);
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    $lote = (int) DB::table('inventory_batches')->where('business_product_id', $e->arroz->id)->value('id');
    expect((int) DB::table('inventory_reservations')->where('sale_id', $id)->value('batch_id'))->toBe($lote);

    $e->mover($e->dueno, $id, 2)->assertOk();
    DB::table('inventory_batches')->where('id', $lote)->update(['expiration_date' => now()->subDays(2)->toDateString()]);
    app(ExistenciasDelPedido::class)->consumir(OrdersSales::findOrFail($id), null);

    $reservas = DB::table('inventory_reservations')->where('sale_id', $id)->orderBy('id')->get(['status', 'batch_id']);
    expect($reservas->pluck('status')->all())->toBe(['released', 'consumed'])
        ->and($reservas[1]->batch_id)->toBeNull()
        ->and((float) DB::table('inventory_movements')->where('sale_item_id', DB::table('sale_items')->where('sale_id', $id)->value('id'))
            ->where('movement_type', 'sale')->sum('quantity_delta'))->toBe(-2.0);
});
