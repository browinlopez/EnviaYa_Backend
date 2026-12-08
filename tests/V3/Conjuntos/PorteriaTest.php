<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el celador abre su turno, sin turno no anota, y lo cierra', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->celador);

    $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Pedro'])
        ->assertStatus(409)->assertJsonPath('reason', 'sin_turno');

    $this->postJson('/v1/conjunto/turno/iniciar')->assertCreated()->assertJsonPath('data.abierto', true);
    $this->postJson('/v1/conjunto/turno/iniciar')->assertStatus(409);
    $this->getJson('/v1/conjunto/turno')->assertOk()->assertJsonPath('data.abierto', true);
    $this->postJson('/v1/conjunto/turno/terminar')->assertOk()->assertJsonPath('data.abierto', false);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/turnos')->assertOk()->assertJsonPath('resumen.turnos', 1)
        ->assertJsonPath('data.0.user_id', $c->celador->getKey());
});

it('el celador anota un visitante en su apartamento, marca la salida y el libro lo muestra como antes', function () {
    $c = Conjunto::armar();
    $c->enTurno();

    $id = $this->postJson('/v1/conjunto/porteria/visitantes', [
        'kind' => 'servicio', 'visitor_name' => 'Gas Natural', 'visitor_document' => '1234567890',
        'visitor_phone' => '3001234567', 'tower' => 'Torre 2', 'apartment' => '201',
    ])->assertCreated()->json('entry_id');

    $fila = DB::table('complex_entries')->where('id', $id)->first();
    expect($fila->kind)->toBe('service')->and($fila->method)->toBe('manual')->and($fila->complex_unit_id)->not->toBeNull();

    $this->getJson('/v1/conjunto/porteria/adentro')->assertOk()->assertJsonPath('data.0.destino', 'T2-201');
    $this->putJson("/v1/conjunto/porteria/entradas/{$id}/salida")->assertOk();
    $this->putJson("/v1/conjunto/porteria/entradas/{$id}/salida")->assertStatus(409);

    // El celador ve el documento enmascarado; el administrador, completo.
    $libro = $this->getJson('/v1/conjunto/porteria/entradas')->assertOk();
    expect($libro->json('data.0'))->toMatchArray([
        'kind' => 'servicio', 'method' => 'manual', 'tower' => '2', 'apartment' => '201',
        'orders' => null, 'orders_count' => 0, 'visitor_document' => '••••7890',
    ])->and($libro->json('conteos.servicio'))->toBe(1);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/porteria/entradas?kind=externos')->assertOk()
        ->assertJsonPath('data.0.visitor_document', '1234567890');
    $this->getJson('/v1/conjunto/resumen')->assertOk()->assertJsonPath('hoy.externos', 1);
});

it('el celador pide autorización, el residente la ve y la contesta, y el celador ve la respuesta', function () {
    $c = Conjunto::armar();
    $ana = $c->vecino('3', '301');
    $otro = $c->vecino('3', '302');
    $c->enTurno();

    $this->postJson('/v1/conjunto/porteria/autorizaciones', ['visitor_name' => 'Tía Rosa', 'tower' => '5', 'apartment' => '501'])
        ->assertUnprocessable()->assertJsonPath('reason', 'sin_residentes');

    $id = $this->postJson('/v1/conjunto/porteria/autorizaciones', ['visitor_name' => 'Tía Rosa', 'tower' => 'T3', 'apartment' => '301'])
        ->assertCreated()->assertJsonPath('state', 'pendiente')->assertJsonPath('residents_notified', 1)->json('id');
    expect(DB::table('complex_entry_requests')->where('id', $id)->value('status'))->toBe('pending');

    Sanctum::actingAs($otro);
    $this->getJson('/v1/porteria/visitas')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/v1/porteria/visitas/{$id}/respuesta", ['decision' => 'si'])->assertNotFound();

    Sanctum::actingAs($ana);
    $this->getJson('/v1/porteria/visitas')->assertOk()
        ->assertJsonPath('data.0.visitor_name', 'Tía Rosa')->assertJsonPath('data.0.tower', '3');
    $this->postJson("/v1/porteria/visitas/{$id}/respuesta", ['decision' => 'si'])->assertOk()->assertJsonPath('state', 'autorizada');
    $this->postJson("/v1/porteria/visitas/{$id}/respuesta", ['decision' => 'no'])->assertStatus(409);

    Sanctum::actingAs($c->celador);
    $this->getJson("/v1/conjunto/porteria/autorizaciones/{$id}")->assertOk()
        ->assertJsonPath('state', 'autorizada')->assertJsonPath('answered_by_name', $ana->name);
});

it('el domiciliario entra con su código y el pedido queda unido a la entrada, sin JSON ni contador', function () {
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    $e->direccion = $c->direccion($e->vecino, '4', '402');
    $pedido = Flota::despachado($e);

    Sanctum::actingAs($e->domi);
    $codigo = $this->postJson('/v1/domiciliaries/access-code')->assertOk()->json('code');

    // Otro conjunto no lo deja pasar: no lleva pedidos para allá.
    $otro = Conjunto::armar();
    $otro->enTurno();
    $this->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo])->assertOk()
        ->assertJsonPath('allowed', false)->assertJsonPath('reason', 'sin_pedidos');

    $c->enTurno();
    $respuesta = $this->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo])->assertOk()
        ->assertJsonPath('allowed', true)->assertJsonPath('orders.0.orderSales_id', $pedido)
        ->assertJsonPath('orders.0.tower', '4')->assertJsonPath('orders.0.apartment', '402');
    $entrada = $respuesta->json('entry_id');

    expect(DB::table('complex_entry_sales')->where('complex_entry_id', $entrada)->pluck('sale_id')->all())->toBe([$pedido])
        ->and(DB::table('complex_entries')->where('id', $entrada)->value('method'))->toBe('code');

    // El código ya se gastó.
    $this->postJson('/v1/conjunto/porteria/verificar', ['code' => $codigo])->assertNotFound();

    $libro = $this->getJson('/v1/conjunto/porteria/entradas?kind=domiciliario')->assertOk()->json('data.0');
    expect($libro)->toMatchArray(['kind' => 'domiciliario', 'method' => 'codigo', 'orders_count' => 1])
        ->and($libro['orders'][0])->toMatchArray(['orderSales_id' => $pedido, 'tower' => '4', 'apartment' => '402']);

    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/residentes')->assertOk()->assertJsonPath('resumen.domicilios', 1);
    $this->getJson('/v1/conjunto/reportes')->assertOk()
        ->assertJsonPath('totales.pedidos', 1)->assertJsonPath('libro.pedidos_recibidos', 1)
        ->assertJsonPath('por_torre.0.torre', '4');
});

it('el reporte del panel filtra por conjunto con la residencia del comprador, también la ya cerrada', function () {
    $c = Conjunto::armar();
    $e = Pedidos::armar();
    Flota::aceptado($e);
    $cuantos = fn () => $this->getJson('/v1/admin/reports/operational?complex_id='.$c->id)->assertOk()
        ->json('totals.total_orders');

    Sanctum::actingAs(Personas::con(4));
    expect($cuantos())->toBe(0);

    $direccion = $c->direccion($e->vecino, '1', '101');
    expect($cuantos())->toBe(1);

    // Se mudó: sus pedidos de cuando vivía ahí siguen contando para el conjunto, como `buyer_complex`.
    $direccion->update(['state' => 0]);
    expect($cuantos())->toBe(1)
        ->and($this->getJson('/v1/admin/reports/operational?complex_id='.$c->id)->json('filters.0.value'))
        ->toBe(DB::table('residential_complexes')->where('id', $c->id)->value('name'));
});
