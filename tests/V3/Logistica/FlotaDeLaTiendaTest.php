<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Negocios\Tiendas;
use Tests\V3\Ventas\Pedidos;

it('el domiciliario solo ve por tomar lo de las tiendas a las que está vinculado', function () {
    $e = Pedidos::armar();
    $mio = Flota::aceptado($e);

    // Una tienda ajena con su propio pedido listo.
    $ajena = Pedidos::armar();
    Flota::aceptado($ajena);

    Flota::como($e->domi);
    $this->getJson('/v1/domiciliaries/pedidos')->assertOk()
        ->assertJsonPath('resumen.por_tomar', 1)->assertJsonPath('orders.0.order_id', $mio);

    // Tomar el de la tienda ajena no se puede: la V3 exige el vínculo.
    $otro = DB::table('sales')->where('business_id', $ajena->negocio->id)->value('id');
    $e->mover($e->domi, (int) $otro, 3, ['user_id' => $e->domi->getKey()])->assertStatus(422)
        ->assertJsonPath('reason', 'no_vinculado');
});

it('otra tienda no ve, no despacha, no le recibe plata ni desvincula a un domiciliario ajeno', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    [$otroDueno, $otroNegocio] = Tiendas::conDueno();
    Surtido::oferta($otroNegocio, 2000, 5);

    Flota::como($otroDueno);
    $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertNotFound();
    $this->postJson("/v1/negocio/domiciliarios/{$domi}/documentos", ['type' => 'soat'])->assertNotFound();
    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => 1000], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertNotFound();
    $this->deleteJson("/v1/negocio/domiciliarios/{$domi}")->assertNotFound();
    $this->getJson('/v1/negocio/domiciliarios')->assertOk()->assertJsonCount(0, 'domiciliaries');
    $this->getJson('/v1/negocio/efectivo')->assertOk()->assertJsonCount(0, 'domiciliarios');

    expect(DB::table('business_couriers')->where('courier_id', $domi)->value('status'))->toBe(1);
});

it('la tienda quita a su domiciliario solo cuando no lleva pedidos ni le debe plata, y deja de verlo', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e);

    Flota::como($e->dueno);
    $this->deleteJson("/v1/negocio/domiciliarios/{$domi}")->assertStatus(422);

    Flota::entregar($e, $id, $e->domi);
    Flota::como($e->dueno);
    $this->deleteJson("/v1/negocio/domiciliarios/{$domi}")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Te debe'));

    $total = (float) DB::table('sales')->where('id', $id)->value('total');
    $this->postJson("/v1/negocio/efectivo/{$domi}/entregas", ['amount' => $total], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertCreated();
    $this->deleteJson("/v1/negocio/domiciliarios/{$domi}")->assertOk();

    // El vínculo queda en 0 (las asignaciones viejas lo referencian) y ya no sale en la flota.
    expect(DB::table('business_couriers')->where('courier_id', $domi)->value('status'))->toBe(0);
    $this->getJson('/v1/negocio/domiciliarios')->assertOk()->assertJsonCount(0, 'domiciliaries');
    $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertNotFound();
});

it('la ficha, el rendimiento y los ingresos del domiciliario salen de sus entregas en la V3', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e, unidades: 2);
    Flota::entregar($e, $id, $e->domi);
    $fee = (float) DB::table('sales')->where('id', $id)->value('courier_fee');

    Flota::como($e->dueno);
    $ficha = $this->getJson("/v1/negocio/domiciliarios/{$domi}")->assertOk();
    expect($ficha->json('actividad.entregas'))->toBe(1)
        ->and((float) $ficha->json('actividad.ganado'))->toBe($fee)
        ->and($ficha->json('actividad.entregas_hoy'))->toBe(1)
        ->and($ficha->json('pedidos.0.orderSales_id'))->toBe($id)
        ->and($ficha->json('pedidos.0.state'))->toBe(4)
        ->and((float) $ficha->json('pagos.efectivo_cobrado'))->toBe((float) DB::table('sales')->where('id', $id)->value('total'))
        ->and($ficha->json('documentos.0.tipo'))->toBe('cedula');

    $rendimiento = $this->getJson('/v1/negocio/domiciliarios/rendimiento')->assertOk();
    expect($rendimiento->json('domiciliarios.0.domiciliary_id'))->toBe($domi)
        ->and((int) $rendimiento->json('domiciliarios.0.delivered'))->toBe(1)
        ->and($rendimiento->json('totales.delivered'))->toBe(1);

    Flota::como($e->domi);
    $this->postJson('/v1/domiciliaries/incomeDomiciliary', ['domiciliary_id' => $domi])->assertOk()
        ->assertJsonPath('total_deliveries', 1)->assertJsonPath('weekly_current_total', 1);
    $this->postJson('/v1/domiciliaries/showDomiciliary')->assertOk()->assertJsonPath('domiciliary_id', $domi);
});

it('la reseña del domiciliario recalcula su calificación y se lista con los nombres de antes', function () {
    $e = Pedidos::armar();
    $domi = Flota::domiId($e->domi);
    $id = Flota::despachado($e);
    Flota::entregar($e, $id, $e->domi);

    Flota::como($e->vecino);
    $this->postJson('/v1/reviews/store', [
        'user_id' => $e->vecino->getKey(), 'type' => 'domiciliary', 'id' => $domi, 'qualification' => 4, 'comment' => 'Rápido',
    ])->assertCreated()->assertJsonPath('review.domiciliary_id', $domi)->assertJsonPath('review.state', 1);

    expect((float) DB::table('couriers')->where('id', $domi)->value('qualification'))->toBe(4.0)
        ->and(DB::table('courier_reviews')->where('courier_id', $domi)->count())->toBe(1);

    $this->postJson('/v1/reviews/domiciliary/by', ['domiciliary_id' => $domi])->assertOk()
        ->assertJsonPath('reviews.0.comment', 'Rápido')
        ->assertJsonPath('reviews.0.domiciliary.domiciliary_id', $domi);
});

it('el SOS del domiciliario queda como incidente grave a su nombre, y su código de portería ya sale (3.7)', function () {
    $e = Pedidos::armar();

    Flota::como($e->domi);
    $alerta = $this->postJson('/v1/sos', ['latitude' => 4.61, 'longitude' => -74.08])->assertCreated()->json('id');
    $this->patchJson("/v1/sos/{$alerta}", ['type' => 'robo'])->assertOk();

    expect(DB::table('safety_incidents')->where('id', $alerta)->first(['courier_id', 'type', 'severity', 'status']))
        ->toEqual((object) ['courier_id' => Flota::domiId($e->domi), 'type' => 'theft', 'severity' => 'severe', 'status' => 0]);

    $this->postJson('/v1/domiciliaries/access-code')->assertOk()->assertJsonStructure(['code', 'expires_in', 'expires_at']);
    Flota::como(Personas::con(1));
    $this->patchJson("/v1/sos/{$alerta}", ['type' => 'otro'])->assertForbidden();
});
