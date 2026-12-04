<?php

use App\Models\Order\OrdersSales;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// La invariante que más dinero protege: el cuerpo de la petición no decide precio, estado ni pago.

/** @return array{fila: object, precio: float, pedido: OrdersSales, escenario: Pedidos} */
function intentarInyectar(array $extra, ?Pedidos $e = null): array
{
    $e ??= Pedidos::armar();
    $precio = (float) $e->arroz->getRawOriginal('price');

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 3)], $extra)
        ->assertCreated()->json('order.order_id');

    return [
        'fila' => DB::table('sales')->where('id', $id)->first(),
        'precio' => $precio,
        'pedido' => OrdersSales::findOrFail($id),
        'escenario' => $e,
    ];
}

it('mandar el total en el cuerpo no cambia el total', function () {
    $x = intentarInyectar([
        'total' => 1,
        'subtotal' => 1,
        'domicilio' => 0,
        'discount' => 99999,
    ]);

    // No un número redondo: que el total sale del precio del servidor.
    expect((float) $x['fila']->subtotal)->toBe($x['precio'] * 3);
    expect((float) $x['pedido']->total)->toBeGreaterThan($x['precio'] * 3 - 0.01);
    expect((float) $x['pedido']->total)->not->toBe(1.0);
    expect((float) $x['fila']->discount)->toBe(0.0);
});

it('mandar payment_state = paid no deja un pedido pagado sin pagar', function () {
    // Un pedido «pagado» es uno que la tienda prepara y nadie cobró.
    $x = intentarInyectar(['payment_state' => 'paid']);

    expect($x['pedido']->payment_state)->toBe('pending_cash');
    expect(DB::table('payments')->where('sale_id', $x['fila']->id)->value('status'))->toBe('pending');
});

it('mandar el estado no salta la cola del tablero', function () {
    // Un pedido que naciera entregado nunca lo vería la tienda y se facturaría sin prepararlo.
    $x = intentarInyectar(['state' => 4]);

    expect($x['pedido']->state)->toBe(1);
    expect($x['fila']->status)->toBe('pending');
});

it('mandar la comision o la tarifa del domiciliario no las cambia', function () {
    $x = intentarInyectar([
        'domiciliary_fee' => 0,
        'platform_fee' => 0,
        'delivery_subsidy' => 99999,
    ]);

    // No se afirma un valor: las tarifas salen de los ajustes y pueden cambiar sin tocar esto.
    expect((float) $x['fila']->delivery_subsidy)->not->toBe(99999.0);

    $suma = (float) $x['fila']->courier_fee + (float) $x['fila']->platform_fee;
    expect($suma)->toBeGreaterThan(0.0);
});

it('mandar un domiciliario no se lo asigna', function () {
    // Un domiciliario real: inyectar `null` pasaría sin haber intentado nada.
    $e = Pedidos::armar();
    $domi = (int) DB::table('couriers')->where('user_id', $e->domi->getKey())->value('id');
    expect($domi)->toBeGreaterThan(0);

    $x = intentarInyectar(['domiciliary_id' => $domi], $e);

    expect($x['pedido']->domiciliary_id)->toBeNull();
    expect(DB::table('delivery_assignments')->where('sale_id', $x['fila']->id)->exists())->toBeFalse();
});

it('mandar un cupon por su id no aplica el descuento', function () {
    // El descuento se gana escribiendo el código, que es lo que se valida y gasta un uso.
    Sanctum::actingAs(Personas::con(4));
    $cupon = (int) test()->postJson('/v1/admin/marketing/coupons', [
        'code' => 'INYECTADO', 'type' => 'percent', 'value' => 50,
        'starts_at' => now()->subDay()->toDateString(), 'ends_at' => now()->addWeek()->toDateString(),
    ])->assertCreated()->json('id');

    $x = intentarInyectar(['coupon_id' => $cupon]);

    expect(DB::table('sale_discounts')->where('sale_id', $x['fila']->id)->exists())->toBeFalse();
    expect((float) $x['fila']->discount)->toBe(0.0);
    expect(DB::table('sale_discounts')->where('coupon_id', $cupon)->count())->toBe(0);
});

it('mandar stock_descontado no evita que baje el inventario', function () {
    // Puesta desde fuera, la marca dejaría vender lo que la tienda no tiene.
    $e = Pedidos::armar();
    $antes = (float) Surtido::saldo($e->arroz)->reserved;
    $disponible = (int) $e->arroz->fresh()->amount;

    intentarInyectar(['stock_descontado' => true], $e);

    expect((float) Surtido::saldo($e->arroz)->reserved)->toBe($antes + 3);
    expect((int) $e->arroz->fresh()->amount)->toBe($disponible - 3);
});

it('el pedido se crea a nombre de quien tiene la sesion, no del buyer_id que manden', function () {
    // Con el buyer_id de otro, el pedido saldría a su nombre, con su dirección y su historial.
    $e = Pedidos::armar();
    $otro = (int) DB::table('buyers')->where('user_id', Personas::con(1)->getKey())->value('id');
    $mio = (int) DB::table('buyers')->where('user_id', $e->vecino->getKey())->value('id');

    $x = intentarInyectar(['buyer_id' => $otro], $e);

    expect((int) $x['fila']->buyer_id)->toBe($mio);
    expect((int) $x['fila']->buyer_id)->not->toBe($otro);
});

it('el modelo deja las cifras fillable, y por eso hace falta todo lo de arriba', function () {
    // Lo único que protege es que `ArmadoDelPedido` arme la venta campo por campo, no el modelo.
    $fillable = (new OrdersSales)->getFillable();

    expect($fillable)->toContain('subtotal');
    expect($fillable)->toContain('discount');
    expect($fillable)->toContain('status');
    expect($fillable)->toContain('platform_fee');

    // El único de los peligrosos que el modelo sí para.
    expect($fillable)->not->toContain('stock_descontado');
});
