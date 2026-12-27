<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Ventas\Pedidos;

// Regla del dueño (2026-12-26): el total del día cuenta los aceptados; los cancelados van aparte.
beforeEach(function () {
    $e = Pedidos::armar();
    $pedir = fn (array $extra = []) => (int) $e->pedir([Pedidos::unidades($e->arroz->product_id, 1)], $extra)
        ->assertCreated()->json('order.order_id');

    $this->e = $e;
    $this->nuevo = $pedir();
    $this->aceptado = $pedir();
    $e->mover($e->dueno, $this->aceptado, 2)->assertOk();
    $this->entregado = $pedir(['pickup' => true, 'address_id' => null]);
    $e->mover($e->dueno, $this->entregado, 2)->assertOk();
    $e->mover($e->dueno, $this->entregado, 4, ['pin' => PinDeEntrega::de($this->entregado)])->assertOk();
    $this->rechazado = $pedir();
    $this->canceladoTarde = $pedir();
    $e->mover($e->dueno, $this->canceladoTarde, 2)->assertOk();

    Sanctum::actingAs($e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$this->rechazado}/cancelar", ['motivo' => 'No hay arroz'])->assertOk();
    $this->putJson("/v1/negocio/pedidos/{$this->canceladoTarde}/cancelar", ['motivo' => 'Se fue la luz'])->assertOk();
});

it('los pedidos de hoy del panel cuentan solo los aceptados y dicen los cancelados aparte', function () {
    $this->getJson('/v1/negocio/me')->assertOk()
        ->assertJsonPath('stats.hoy', 2)
        ->assertJsonPath('stats.cancelados_hoy', 2)
        ->assertJsonPath('stats.nuevos', 1);
});

it('la lista del tablero trae los cancelados, pero sus totales los separan de los aceptados', function () {
    $r = $this->getJson('/v1/negocio/pedidos?periodo=hoy')->assertOk();

    expect(collect($r->json('orders'))->pluck('order_id')->all())->toContain($this->rechazado, $this->canceladoTarde)
        ->and($r->json('totales.aceptados'))->toBe(2)
        ->and($r->json('totales.cancelados'))->toBe(2)
        ->and($r->json('totales.entregados'))->toBe(1);
});

it('el cierre del día lista los cancelados aparte y sin plata', function () {
    $c = $this->getJson('/v1/negocio/cierre-del-dia')->assertOk()->json();
    $porId = collect($c['cancelados'])->keyBy('order_id');

    expect($c['pedidos_entregados'])->toBe(1)
        ->and(collect($c['pedidos'])->pluck('order_id')->all())->toBe([$this->entregado])
        ->and($c['pedidos_cancelados'])->toBe(2)
        ->and($porId->keys()->sort()->values()->all())->toBe([$this->rechazado, $this->canceladoTarde])
        ->and($porId[$this->rechazado]['rechazado'])->toBeTrue()
        ->and($porId[$this->rechazado]['motivo'])->toBe('No hay arroz')
        ->and($porId[$this->canceladoTarde]['rechazado'])->toBeFalse()
        ->and((float) $c['ventas'])->toBe((float) $c['valor_pedidos']);
});

it('el tablero por periodo cuenta los aceptados con el mostrador y los cancelados por el día en que se cancelaron', function () {
    $this->postJson('/v1/negocio/ventas-mostrador', [
        'lineas' => [['products_id' => $this->e->arroz->product_id, 'amount' => 1]], 'forma_de_pago' => 'efectivo',
    ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();
    // Aceptado hoy y cancelado mañana: cuenta en el periodo de mañana, no en el de hoy.
    $cancelaManana = (int) $this->e->pedir([Pedidos::unidades($this->e->arroz->product_id, 1)])->assertCreated()->json('order.order_id');
    $this->e->mover($this->e->dueno, $cancelaManana, 2)->assertOk();
    $this->travel(1)->days();
    Sanctum::actingAs($this->e->dueno);
    $this->putJson("/v1/negocio/pedidos/{$cancelaManana}/cancelar", ['motivo' => 'Cerramos temprano'])->assertOk();

    $dia = now()->subDay()->toDateString();
    $t = $this->getJson("/v1/negocio/pedidos/historial?desde={$dia}&hasta={$dia}")->assertOk()->json('totales');

    // `pedidos` y `cancelados` siguen a la lista, como los lee la app publicada.
    expect($t['pedidos'])->toBe(4)
        ->and($t['cerrados'])->toBe(4)
        ->and($t['entregados'])->toBe(1)
        ->and($t['cancelados'])->toBe(3)
        ->and($t['aceptados'])->toBe(3)
        ->and($t['aceptados_app'])->toBe(2)
        ->and($t['aceptados_mostrador'])->toBe(1)
        ->and($t['cancelados_aparte'])->toBe(2);

    $siguiente = now()->toDateString();
    $despues = $this->getJson("/v1/negocio/pedidos/historial?desde={$siguiente}&hasta={$siguiente}")->assertOk()->json('totales');

    expect($despues['aceptados'])->toBe(0)
        ->and($despues['cancelados_aparte'])->toBe(1)
        ->and($despues['pedidos'])->toBe(0);
});
