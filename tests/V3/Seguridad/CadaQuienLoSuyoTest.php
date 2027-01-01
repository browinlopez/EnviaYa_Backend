<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('al entregar, el comprador deja de ver dónde anda el domiciliario; sin sesión, 401', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e);
    Flota::como($e->domi);
    $this->postJson('/v1/orders/geolocation', ['domiciliary_id' => $domi, 'orderSales_id' => $id, 'latitude' => 4.61, 'longitude' => -74.08])
        ->assertCreated();
    Flota::como($e->vecino);
    $this->getJson("/v1/orders/geolocation/latest?domiciliary_id={$domi}")->assertOk();

    Flota::entregar($e, $id, $e->domi);
    Flota::como($e->vecino);
    $this->getJson("/v1/orders/geolocation/latest?domiciliary_id={$domi}")->assertForbidden();

    app('auth')->forgetGuards();
    $this->getJson("/v1/orders/geolocation/latest?domiciliary_id={$domi}")->assertUnauthorized();
});

it('no se cuelga un reclamo del pedido de otro; sin sesión no se radica; cada quien ve los suyos', function () {
    $e = Pedidos::armar();
    $id = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $otro = Personas::con(1);
    $antes = DB::table('support_requests')->count();

    Sanctum::actingAs($otro);
    $this->postJson('/v1/ayuda', ['type' => 'reclamo', 'subject' => 'Del pedido de otro', 'description' => 'A ver si cuela.', 'order_id' => $id])
        ->assertForbidden();
    $this->postJson('/v1/ayuda', ['type' => 'felicitacion', 'subject' => 'Todo bien', 'description' => 'Gracias.'])->assertStatus(422);
    $this->postJson('/v1/ayuda', ['type' => 'sugerencia', 'subject' => 'Ajeno', 'description' => 'y'])->assertCreated();
    expect(DB::table('support_requests')->count())->toBe($antes + 1);

    Sanctum::actingAs($e->vecino);
    $this->postJson('/v1/ayuda', ['type' => 'sugerencia', 'subject' => 'Mío', 'description' => 'x'])->assertCreated();
    $r = $this->getJson('/v1/ayuda')->assertOk();
    expect(collect($r->json('data'))->pluck('subject')->all())->toBe(['Mío']);

    app('auth')->forgetGuards();
    $this->postJson('/v1/ayuda', ['type' => 'peticion', 'subject' => 'Hola', 'description' => 'Sin cuenta.'])->assertUnauthorized();
});

it('el dueño relaciona un pedido de su tienda en un reclamo, y no uno de otra', function () {
    $e = Pedidos::armar();
    $otra = Pedidos::armar();
    $suyo = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $ajeno = (int) $otra->pedir([Pedidos::unidades($otra->arroz->product_id, 1)])->assertCreated()->json('order.order_id');

    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/ayuda', ['type' => 'reclamo', 'subject' => 'El efectivo', 'description' => 'Pasó.', 'order_id' => $suyo])
        ->assertCreated();
    $this->postJson('/v1/ayuda', ['type' => 'reclamo', 'subject' => 'Otro', 'description' => 'Otro', 'order_id' => $ajeno])
        ->assertForbidden();
});

it('no se guarda una dirección a nombre de otra persona, ni en una torre que el conjunto no tiene', function () {
    $c = Conjunto::armar(['towers_count' => 4]);
    $yo = Personas::con(1);
    $otro = Personas::con(1);
    Sanctum::actingAs($yo);

    $this->postJson('/v1/users/addresses/add', ['user_id' => $otro->getKey(), 'address' => 'Calle falsa 123'])->assertForbidden();
    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $yo->getKey(), 'address' => 'Calle 84', 'complex_id' => $c->id, 'tower' => '7', 'apartment' => '301',
    ])->assertStatus(422)->assertJsonValidationErrors('tower');
    $this->postJson('/v1/users/addresses/add', [
        'user_id' => $yo->getKey(), 'address' => 'Calle 84', 'complex_id' => $c->id, 'tower' => '4', 'apartment' => '301',
    ])->assertCreated();

    expect(DB::table('user_addresses')->where('user_id', $otro->getKey())->count())->toBe(0);
});

it('el buscador de clientes no vuelca el usuario entero, y un comprador no prueba teléfonos ajenos', function () {
    $e = Pedidos::armar();
    $e->vecino->forceFill(['phone' => '3001112233', 'address' => 'Mi casa secreta'])->save();

    Sanctum::actingAs($e->dueno);
    $cliente = $this->getJson('/v1/negocio/clientes/buscar?telefono=3001112233')->assertSuccessful()->json('cliente');
    expect(array_keys($cliente))->toEqualCanonicalizing(['user_id', 'name', 'email', 'phone', 'afiliado', 'saldo_a_favor', 'es_empleado']);

    $viejo = $this->getJson('/v1/businesses/affiliations/searchBusinesses?phone=3001112233')->assertSuccessful();
    expect(array_keys($viejo->json('user')))->toEqualCanonicalizing(['user_id', 'name', 'email', 'phone'])
        ->and($viejo->getContent())->not->toContain('Mi casa secreta');

    Sanctum::actingAs(Personas::con(1));
    $this->getJson('/v1/businesses/affiliations/searchBusinesses?phone=3001112233')->assertForbidden();
});
