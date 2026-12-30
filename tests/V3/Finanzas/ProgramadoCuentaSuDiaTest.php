<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use App\Services\Devoluciones\MismoDia;
use App\Services\PinDeEntrega;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Un programado pedido ayer para hoy es plata de hoy: Cierre, Terminados y devolución dicen igual.
it('el programado pedido ayer para hoy cuenta hoy en el Cierre, en Terminados y se puede devolver', function () {
    $hoy = Carbon::now('America/Bogota')->setTime(11, 0);
    $this->travelTo($hoy->copy()->subDay()->setTime(15, 0));
    $e = Pedidos::armar();
    $para = $hoy->copy()->setTime(10, 0)->utc()->format('Y-m-d\TH:i:s.v\Z');
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['is_scheduled' => true, 'delivery_date' => $para])
        ->assertCreated()->json('order.order_id');
    $ayer = Carbon::parse(DB::table('sales')->where('id', $id)->value('created_at'))->setTimezone('America/Bogota');
    expect($ayer->isSameDay($hoy->copy()->subDay()))->toBeTrue();

    $this->travelTo($hoy);
    $e->mover($e->dueno, $id, 2)->assertOk();
    $e->mover($e->dueno, $id, 3, ['user_id' => $e->domi->getKey()])->assertOk();
    $e->mover($e->domi, $id, 4, ['pin' => PinDeEntrega::de($id)])->assertOk();

    Sanctum::actingAs($e->dueno);
    $pedidos = fn (?string $fecha = null) => collect($this->getJson('/v1/negocio/cierre-del-dia'.($fecha ? '?fecha='.$fecha : ''))
        ->assertOk()->json('pedidos'))->pluck('order_id')->all();
    expect($pedidos())->toContain($id)
        ->and($pedidos($ayer->toDateString()))->not->toContain($id)
        ->and(app(MismoDia::class)->porQueNo(OrdersSales::findOrFail($id)))->toBeNull();
});
