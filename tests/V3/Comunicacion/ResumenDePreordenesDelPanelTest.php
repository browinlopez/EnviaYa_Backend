<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Ventas\Pedidos;

// El original vive en el primer evento y el final en las líneas: así se mide el ajuste del negocio.
function preordenParaElResumen(int $chat, int $negocio, int $vecino, string $estado, float $original, float $final, bool $ajustada = false, ?int $venta = null): int
{
    $id = (int) DB::table('preorders')->insertGetId([
        'chat_id' => $chat, 'business_id' => $negocio, 'buyer_user_id' => $vecino, 'created_by' => $vecino,
        'origin' => 'cliente', 'status' => $estado, 'is_adjusted' => $ajustada, 'sale_id' => $venta,
        'confirmed_at' => $estado === 'confirmed' ? now() : null,
        'cancelled_at' => $estado === 'cancelled' ? now() : null,
    ]);
    DB::table('preorder_items')->insert([
        'preorder_id' => $id, 'product_name' => 'Acetaminofén', 'quantity' => 1, 'unit_price' => $final,
    ]);
    DB::table('preorder_events')->insert([
        'preorder_id' => $id, 'user_id' => $vecino, 'action' => 'creada', 'after_data' => json_encode(['total' => $original]),
    ]);

    return $id;
}

it('el resumen cuenta creadas, pagadas, canceladas y cuánto ajustan los negocios', function () {
    // Pagada es «ya es venta»: la base exige el pedido que la cobró.
    $e = Pedidos::armar();
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $e->negocio->update(['name' => 'Droguería del Panel']);
    $negocio = $e->negocio;
    $vecino = $e->vecino->getKey();
    $chat = (int) DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $negocio->id]);
    preordenParaElResumen($chat, $negocio->id, $vecino, 'confirmed', 30000, 16000, ajustada: true, venta: $venta);
    preordenParaElResumen($chat, $negocio->id, $vecino, 'cancelled', 10000, 10000);
    preordenParaElResumen($chat, $negocio->id, $vecino, 'pending', 5000, 5000);
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));

    $this->getJson('/v1/admin/preordenes/resumen?days=30')
        ->assertOk()
        ->assertJsonPath('creadas', 3)
        ->assertJsonPath('pagadas', 1)
        ->assertJsonPath('canceladas', 1)
        ->assertJsonPath('pendientes', 1)
        ->assertJsonPath('ajustadas', 1)
        ->assertJsonPath('monto_pagado', 16000)
        ->assertJsonPath('ajuste_total', 14000)
        ->assertJsonPath('negocios.0.nombre', 'Droguería del Panel')
        ->assertJsonPath('negocios.0.creadas', 3)
        ->assertJsonCount(3, 'recientes');

    // El contador de la lista de chats también sale de la tabla, no del texto de los mensajes.
    $fila = collect($this->getJson('/v1/admin/chats')->assertOk()->json())->firstWhere('chat_id', $chat);
    expect((int) $fila['preorders_count'])->toBe(3);
});

it('lo pagado es lo cobrado: resta la promoción que rebajó la venta de la preorden', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/promociones', [
        'texto' => '20% en el arroz', 'productos' => [$e->arroz->product_id], 'tipo' => 'porcentaje', 'porcentaje' => 20, 'hasta' => 'semana',
    ])->assertCreated();
    $venta = (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 2)])->assertCreated()->json('order.order_id');
    expect((float) DB::table('sales')->where('id', $venta)->value('discount'))->toBe(1400.0);
    $chat = (int) DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $e->negocio->id]);
    preordenParaElResumen($chat, $e->negocio->id, $e->vecino->getKey(), 'confirmed', 7000, 7000, venta: $venta);
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));

    $this->getJson('/v1/admin/preordenes/resumen?days=30')->assertOk()
        ->assertJsonPath('monto_pagado', 5600)
        ->assertJsonPath('negocios.0.monto_pagado', 5600);
});

it('solo acepta los periodos del panel', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));

    $this->getJson('/v1/admin/preordenes/resumen?days=13')->assertStatus(422);
    $this->getJson('/v1/admin/preordenes/resumen?days=90')->assertOk()->assertJsonPath('days', 90);
});

it('quien no es del panel no ve las cifras', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/preordenes/resumen')->assertForbidden();
});

it('el detalle de una preorden trae sus renglones, su historia y su pedido', function () {
    $e = Pedidos::armar();
    $vecino = $e->vecino->getKey();
    $chat = (int) DB::table('chats')->insertGetId(['type' => 'private', 'business_id' => $e->negocio->id]);
    $id = preordenParaElResumen($chat, $e->negocio->id, $vecino, 'pending', 12000, 9000, ajustada: true);
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));

    $this->getJson("/v1/admin/preordenes/{$id}")->assertOk()
        ->assertJsonPath('id', $id)
        ->assertJsonPath('chat_id', $chat)
        ->assertJsonPath('cliente', $e->vecino->name)
        ->assertJsonPath('status', 'pending')
        ->assertJsonPath('ajustada', true)
        ->assertJsonPath('total', 9000)
        ->assertJsonPath('lineas.0.producto', 'Acetaminofén')
        ->assertJsonPath('eventos.0.accion', 'creada')
        ->assertJsonPath('eventos.0.despues.total', 12000);

    $this->getJson('/v1/admin/preordenes/999999')->assertNotFound();
});
