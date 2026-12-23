<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('la ficha trae la dirección del último pedido, sus compras y la tienda favorita', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);
    $foto = DB::table('sale_addresses')->where('sale_id', $id)->first();
    $total = (float) DB::table('sales')->where('id', $id)->value('total');

    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/users/'.$e->vecino->getKey().'/resumen')->assertOk()
        ->assertJsonPath('direccion.origen', 'pedido')
        ->assertJsonPath('direccion.direccion', $foto->address_line)
        ->assertJsonPath('direccion.pedido_id', $id)
        ->assertJsonPath('compras.pedidos', 1)
        ->assertJsonPath('compras.gastado', fn ($v) => (float) $v === $total)
        ->assertJsonPath('compras.ultimo.id', $id)
        ->assertJsonPath('compras.ultimo.tienda', $e->negocio->name)
        ->assertJsonPath('compras.tienda_favorita.nombre', $e->negocio->name);
});

it('sin pedidos muestra la dirección registrada con su conjunto, torre y apartamento, y la residencia', function () {
    $c = Conjunto::armar(['name' => 'Andarríos Prueba']);
    $vecino = $c->vecino('3', '402');

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson('/v1/admin/users/'.$vecino->getKey().'/resumen')->assertOk()
        ->assertJsonPath('direccion.origen', 'registrada')
        ->assertJsonPath('direccion.conjunto', 'Andarríos Prueba')
        ->assertJsonPath('direccion.apartamento', '402')
        ->assertJsonPath('residencia.conjunto', 'Andarríos Prueba')
        ->assertJsonPath('residencia.apartamento', '402')
        ->assertJsonPath('residencia.confirmada', true)
        ->assertJsonPath('compras.pedidos', 0)
        ->assertJsonPath('compras.ultimo', null);
    expect($r->json('direccion.torre'))->toContain('3');
});

it('una persona sin nada responde vacío, el id inexistente es 404 y sin permiso es 403', function () {
    $nadie = Personas::con(1);
    Sanctum::actingAs(Personas::con(4));
    $this->getJson('/v1/admin/users/'.$nadie->getKey().'/resumen')->assertOk()
        ->assertJsonPath('direccion', null)->assertJsonPath('residencia', null)->assertJsonPath('compras.pedidos', 0);
    $this->getJson('/v1/admin/users/999999999/resumen')->assertNotFound();

    Sanctum::actingAs($nadie);
    $this->getJson('/v1/admin/users/'.$nadie->getKey().'/resumen')->assertForbidden();
});
