<?php

declare(strict_types=1);

use App\Models\Area;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\ResumenDeArea;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un pedido entregado y otro en camino de la misma tienda, para leerlos desde el panel.
function panelConPedidos(): array
{
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e);
    Flota::entregar($e, $entregado, $e->domi);
    $enCamino = Flota::despachado($e);

    return [$e, $entregado, $enCamino];
}

it('el inicio cuenta ventas, pedidos, flota y bloques desde la V3', function () {
    [$e, $entregado] = panelConPedidos();
    $total = (float) DB::table('sales')->where('id', $entregado)->value('total');
    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia']));

    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();

    $negocio = collect($r->json('top_businesses'))->firstWhere('busines_id', $e->negocio->id);
    $domi = collect($r->json('couriers'))->firstWhere('domiciliary_id', Flota::domiId($e->domi));
    expect((float) $negocio['revenue'])->toBe($total)->and($negocio['orders'])->toBe(1)
        ->and($domi['deliveries'])->toBe(1)->and($domi['active_deliveries'])->toBe(1)
        ->and($domi['available'])->toBe(1)->and($domi['businesses_names'])->toBe($e->negocio->name)
        ->and($r->json('totals.revenue'))->toBeGreaterThanOrEqual($total)
        ->and(collect($r->json('orders_by_state'))->pluck('state')->all())->toContain(3, 4)
        ->and(collect($r->json('recent_orders'))->pluck('orderSales_id')->all())->toContain($entregado)
        ->and($r->json('blocks'))->toHaveKeys(['contabilidad', 'sst', 'comercial'])
        ->and($r->json('blocks.sst.couriers_active'))->toBeGreaterThanOrEqual(1)
        ->and($r->json('blocks.contabilidad'))->toHaveKeys(['settlements_draft', 'payable', 'unpaid_orders']);
});

it('el inicio saca las ventas de mostrador aparte, sin sumarlas a los ingresos de la app', function () {
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e);
    Flota::entregar($e, $entregado, $e->domi);
    $appTotal = (float) DB::table('sales')->where('id', $entregado)->value('total');

    // Una venta de mostrador de la misma tienda: plata que el tablero ignoraba.
    Sanctum::actingAs($e->dueno);
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $e->arroz->product_id, 'amount' => 2]],
        'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    $posTotal = (float) DB::table('sales')
        ->where('business_id', $e->negocio->id)->where('channel', 'pos')->where('status', 'completed')->sum('total');

    Sanctum::actingAs(Personas::con(4, ['area' => 'gerencia']));
    $r = $this->getJson('/v1/admin/overview?range=7')->assertOk();

    expect($posTotal)->toBeGreaterThan(0.0)
        ->and((float) $r->json('totals.pos_revenue'))->toEqual($posTotal)
        ->and($r->json('totals.pos_orders'))->toBe(1)
        // El ingreso de la app no se contamina con el mostrador.
        ->and((float) $r->json('totals.revenue'))->toEqual($appTotal);
});

it('la lista de pedidos sale con las claves de antes, filtra y resume en el servidor', function () {
    [$e, $entregado, $enCamino] = panelConPedidos();
    Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/orders?page=1&business_id={$e->negocio->id}")->assertOk();
    $fila = collect($r->json('data'))->firstWhere('orderSales_id', $entregado);
    expect($r->json('meta.total'))->toBe(2)
        ->and($fila)->toMatchArray([
            'state' => 4, 'payment_state' => 'paid', 'paid' => 1, 'pickup' => 0, 'methods_id' => 1,
            'busines_id' => $e->negocio->id, 'domiciliary_id' => Flota::domiId($e->domi), 'weighing_state' => 0,
            'address' => 'Calle 10 # 5-20',
        ])
        ->and($fila['buyer_name'])->toBe($e->vecino->name)
        ->and($r->json('summary.activas'))->toBe(1)
        ->and((float) $r->json('summary.ingresos'))->toBe((float) DB::table('sales')->where('id', $entregado)->value('total'));

    $this->getJson("/v1/admin/orders?page=1&search={$enCamino}")->assertOk()->assertJsonPath('data.0.orderSales_id', $enCamino);
    $this->getJson("/v1/admin/orders?page=1&business_id={$e->negocio->id}&state_group=sin_pago")->assertOk()
        ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.payment_state', 'pending_cash');
});

it('el detalle del pedido trae sus líneas desde `sale_items`', function () {
    [, $entregado] = panelConPedidos();
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/orders/{$entregado}")->assertOk();
    $linea = DB::table('sale_items')->where('sale_id', $entregado)->first();
    expect($r->json('orderSales_id'))->toBe($entregado)
        ->and($r->json('items'))->toHaveCount(1)
        ->and($r->json('items.0'))->toMatchArray(['orderDet_id' => $linea->id, 'amount' => 1, 'sale_unit' => 'unidad'])
        ->and($r->json('items.0.name'))->toBeString();
    $this->getJson('/v1/admin/orders/999999999')->assertNotFound();
});

it('el panel de pedidos y pagos es solo del equipo', function () {
    [$e] = panelConPedidos();
    Sanctum::actingAs($e->dueno);
    $this->getJson('/v1/admin/orders')->assertForbidden();
    $this->getJson('/v1/admin/payments')->assertForbidden();
});

it('los pagos salen con el vocabulario de antes y el resumen cuenta lo cobrado', function () {
    [$e, $entregado] = panelConPedidos();
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}")->assertOk();
    $cobrado = collect($r->json('data'))->firstWhere('orderSales_id', $entregado);
    $monto = (float) DB::table('payments')->where('sale_id', $entregado)->value('amount');
    expect($r->json('meta.total'))->toBe(2)
        ->and($cobrado)->toMatchArray(['status' => 'approved', 'payment_status' => 1, 'provider' => 'cash',
            'order_state' => 4, 'busines_id' => $e->negocio->id, 'refund_id' => null, 'refund_status' => null])
        ->and((float) $r->json('summary.recaudado'))->toBe($monto)
        ->and((float) $r->json('summary.efectivo'))->toBe($monto)
        ->and($r->json('summary.pendienteN'))->toBe(1);

    $this->getJson("/v1/admin/payments?page=1&business_id={$e->negocio->id}&status_group=aprobados")
        ->assertOk()->assertJsonPath('meta.total', 1);
});

it('crea un domiciliario desde el panel con su cuenta, su ficha y su rol', function () {
    Sanctum::actingAs(Personas::con(4));

    $r = $this->postJson('/v1/admin/domiciliaries', [
        'name' => 'Moto Nueva', 'email' => 'moto-nueva-v3@vecipaya.test', 'password' => 'secreta1',
        'document' => '1020304050', 'available' => true,
    ])->assertCreated();

    $ficha = DB::table('couriers')->where('id', $r->json('domiciliary_id'))->first();
    expect($ficha->document)->toBe('1020304050')->and($ficha->is_available)->toBeTrue()
        ->and(app(RolesDelUsuario::class)->rolDe((int) $ficha->user_id))->toBe(3);

    // Un comprador que ya existe pasa a domiciliario; dos veces no.
    $vecino = Personas::con(1);
    $this->postJson('/v1/admin/domiciliaries', ['user_id' => $vecino->getKey()])->assertCreated();
    expect(app(RolesDelUsuario::class)->rolDe((int) $vecino->getKey()))->toBe(3);
    $this->postJson('/v1/admin/domiciliaries', ['user_id' => $vecino->getKey()])->assertStatus(422);
    $this->postJson('/v1/admin/domiciliaries', ['name' => 'X', 'email' => 'moto-nueva-v3@vecipaya.test', 'password' => 'secreta1'])
        ->assertStatus(422)->assertJsonValidationErrors('email');
});

it('la ficha del domiciliario y su edición leen y escriben `couriers`', function () {
    [$e, , $enCamino] = panelConPedidos();
    $id = Flota::domiId($e->domi);
    DB::table('courier_reviews')->insert(['courier_id' => $id, 'buyer_id' => DB::table('buyers')
        ->where('user_id', $e->vecino->getKey())->value('id'), 'qualification' => 5, 'comment' => 'Rápido']);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/domiciliaries/{$id}")->assertOk();
    expect($r->json('domiciliary_id'))->toBe($id)
        ->and(collect($r->json('active_orders'))->pluck('orderSales_id')->all())->toBe([$enCamino])
        ->and($r->json('recent_deliveries'))->toHaveCount(1)
        ->and($r->json('reviews.0.comment'))->toBe('Rápido')
        ->and($r->json('businesses.0.busines_id'))->toBe($e->negocio->id)
        ->and($r->json('contract'))->toBeNull();

    // Con un pedido encima no se apaga; bloquearlo avisa que quedó sin repartidor.
    $this->putJson("/v1/admin/domiciliaries/{$id}", ['available' => false])->assertStatus(422);
    $this->putJson("/v1/admin/domiciliaries/{$id}", ['blocked' => true])->assertOk()
        ->assertJsonPath('orphaned_orders', 1)->assertJsonPath('account_active', 0)->assertJsonPath('available', 0);
    $this->putJson("/v1/admin/domiciliaries/{$id}", ['document' => '999', 'state' => false])->assertOk()
        ->assertJsonPath('document', '999')->assertJsonPath('state', 0);
    $this->getJson('/v1/admin/domiciliaries/999999999')->assertNotFound();
});

it('la lista de domiciliarios se acota a los vinculados de una tienda', function () {
    [$e] = panelConPedidos();
    Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $this->getJson("/v1/admin/domiciliaries?business_id={$e->negocio->id}")->assertOk()
        ->assertJsonCount(1)->assertJsonPath('0.domiciliary_id', Flota::domiId($e->domi));
});

it('SST: documentos en español en la API e inglés en la V3, con su situación y resumen', function () {
    $e = Pedidos::armar();
    $id = Flota::domiId($e->domi);
    Sanctum::actingAs(Personas::con(4));

    $nuevo = $this->postJson('/v1/admin/sst/documentos', [
        'domiciliary_id' => $id, 'type' => 'licencia', 'expires_at' => now()->subDay()->toDateString(),
    ])->assertCreated()->json('id');
    expect(DB::table('courier_documents')->where('id', $nuevo)->value('type'))->toBe('license');

    $r = $this->getJson("/v1/admin/sst/documentos?domiciliary_id={$id}&type=licencia")->assertOk();
    expect($r->json('data'))->toHaveCount(1)
        ->and($r->json('data.0'))->toMatchArray(['type' => 'licencia', 'domiciliary_id' => $id, 'situation' => 'vencido', 'state' => 1])
        ->and($r->json('summary.vencidos'))->toBeGreaterThanOrEqual(1)
        ->and($r->json('summary.domiciliarios_incompletos'))->toBeGreaterThanOrEqual(1);

    $this->putJson("/v1/admin/sst/documentos/{$nuevo}", ['state' => false, 'number' => 'L-1'])->assertOk();
    expect(DB::table('courier_documents')->where('id', $nuevo)->first(['status', 'number']))
        ->toEqual((object) ['status' => 0, 'number' => 'L-1']);
    $this->deleteJson("/v1/admin/sst/documentos/{$nuevo}")->assertOk();
    expect(DB::table('courier_documents')->where('id', $nuevo)->exists())->toBeFalse();
});

it('SST: incidentes con tipo y gravedad en español, y no se cierran sin acciones', function () {
    $e = Pedidos::armar();
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/sst/incidentes', [
        'domiciliary_id' => Flota::domiId($e->domi), 'occurred_at' => now()->toDateTimeString(),
        'type' => 'robo', 'severity' => 'grave', 'description' => 'Le quitaron la moto',
    ])->assertCreated()->json('id');
    expect(DB::table('safety_incidents')->where('id', $id)->first(['type', 'severity']))
        ->toEqual((object) ['type' => 'theft', 'severity' => 'severe']);

    $r = $this->getJson('/v1/admin/sst/incidentes?state=0')->assertOk();
    expect(collect($r->json('data'))->firstWhere('id', $id))->toMatchArray(['type' => 'robo', 'severity' => 'grave', 'state' => 0])
        ->and($r->json('summary.graves_anio'))->toBeGreaterThanOrEqual(1);

    $this->putJson("/v1/admin/sst/incidentes/{$id}", ['state' => 2])->assertStatus(422);
    $this->putJson("/v1/admin/sst/incidentes/{$id}", ['state' => 2, 'actions' => 'Denuncia y reposición'])->assertOk();
    expect(DB::table('safety_incidents')->where('id', $id)->value('closed_at'))->not->toBeNull();
});

it('ajustes, áreas y auditoría leen sobre la V3', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/settings')->assertOk();
    $areas = $this->getJson('/v1/admin/areas')->assertOk()->json('areas');
    expect(collect($areas)->firstWhere('code', 'sistema')['users_count'])->toBeGreaterThanOrEqual(1);
    $this->getJson('/v1/admin/audits?page=1')->assertOk()->assertJsonMissingPath('unavailable');
});

it('el resumen por área cuenta desde las tablas V3', function () {
    [$e] = panelConPedidos();
    DB::table('safety_incidents')->insert(['courier_id' => Flota::domiId($e->domi), 'occurred_at' => now(),
        'type' => 'theft', 'severity' => 'severe', 'description' => 'x', 'status' => 0]);

    $asuntos = app(ResumenDeArea::class)->asuntosDe(Area::where('code', 'sst')->firstOrFail());
    expect(collect($asuntos)->pluck('clave')->all())->toContain('incidentes_abiertos', 'sin_acuerdo');
    expect(app(ResumenDeArea::class)->paraTodas())->toBeArray();
});
