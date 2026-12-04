<?php

declare(strict_types=1);

use App\Models\Order\OrdersSales;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\V3\Ventas\Pedidos;

it('si la base rechaza el pedido, el cliente recibe un 422 genérico, sin el SQL', function () {
    $e = Pedidos::armar();
    Event::listen('eloquent.created: '.OrdersSales::class, function () {
        throw new QueryException('pgsql_v3', 'update "sales" set "discount" = 10500', [], new Exception('ck_sales_amounts'));
    });

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertStatus(422)
        ->assertJsonPath('message', 'Error al crear la orden');

    expect($r->getContent())->not->toContain('sales')->not->toContain('ck_sales_amounts')
        ->and(DB::table('sales')->where('business_id', $e->negocio->id)->count())->toBe(0);
});
