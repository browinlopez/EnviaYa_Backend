<?php

declare(strict_types=1);

use App\Models\User\UserAddress;
use App\Services\Ajustes;
use App\Services\PinDeEntrega;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

// Filtrar los listados no basta: un favorito guarda el id. La puerta es crear el pedido.
function direccionACoberturaKm(Pedidos $e, float $km): int
{
    // Un grado de latitud son ~111,2 km: basta para medir de este lado del radio.
    return (int) UserAddress::create([
        'user_id' => $e->vecino->getKey(), 'address' => 'Lejos', 'state' => 1,
        'latitude' => Tiendas::LAT + $km / 111.2, 'longitude' => Tiendas::LNG,
    ])->getKey();
}

function ventasDeLaTiendaDeCobertura(Pedidos $e): int
{
    return DB::table('sales')->where('business_id', $e->negocio->id)->count();
}

beforeEach(fn () => Ajustes::guardar(['operacion.radio_maximo_km' => 6.0], null));

it('dentro del radio el pedido se crea', function () {
    $e = Pedidos::armar();

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['address_id' => direccionACoberturaKm($e, 5.5)])
        ->assertCreated();

    expect(ventasDeLaTiendaDeCobertura($e))->toBe(1);
});

it('fuera del radio se rechaza con la distancia y el tope, y no queda nada a medias', function () {
    $e = Pedidos::armar();

    $r = $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['address_id' => direccionACoberturaKm($e, 12.5)])
        ->assertStatus(422)->assertJsonPath('reason', 'out_of_range')->assertJsonPath('max_km', 6);

    expect((float) $r->json('distance_km'))->toBeGreaterThan(12.0)->toBeLessThan(13.0)
        ->and(ventasDeLaTiendaDeCobertura($e))->toBe(0)
        ->and((float) Surtido::saldo($e->arroz)->reserved)->toBe(0.0);
});

it('la cotización ya avisa que no reparte hasta ahí', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->vecino);

    $this->postJson('/v1/orders/cotizar', [
        'busines_id' => $e->negocio->id, 'address_id' => direccionACoberturaKm($e, 12.5),
        'products' => [Pedidos::unidades($e->arroz->product_id, 1)],
    ])->assertOk()->assertJsonPath('reparte', false);
});

it('recoger en el negocio no depende del radio y nace con su código de tres números', function () {
    $e = Pedidos::armar();
    direccionACoberturaKm($e, 12.5);

    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['pickup' => true, 'address_id' => null])
        ->assertCreated()->json('order.order_id');

    expect(PinDeEntrega::de($id))->toMatch('/^\d{3}$/')
        ->and(DB::table('sale_fulfillments')->where('sale_id', $id)->value('delivery_pin_hash'))->not->toBeNull();
});

it('sin coordenadas de la tienda se deja pasar: no se castiga el dato que falta', function () {
    $e = Pedidos::armar();
    DB::table('businesses')->where('id', $e->negocio->id)->update(['latitude' => null, 'longitude' => null]);

    $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['address_id' => direccionACoberturaKm($e, 12.5)])
        ->assertCreated();
});

it('en cero no hay límite, y el límite se mueve desde el panel', function () {
    $e = Pedidos::armar();
    $lejos = direccionACoberturaKm($e, 12.5);
    $pedir = fn () => $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], ['address_id' => $lejos]);

    $pedir()->assertStatus(422);

    Ajustes::guardar(['operacion.radio_maximo_km' => 20.0], null);
    $pedir()->assertCreated();

    Ajustes::guardar(['operacion.radio_maximo_km' => 0], null);
    $pedir()->assertCreated();
});
