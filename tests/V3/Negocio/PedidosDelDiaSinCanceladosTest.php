<?php

declare(strict_types=1);

use App\Services\PinDeEntrega;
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
