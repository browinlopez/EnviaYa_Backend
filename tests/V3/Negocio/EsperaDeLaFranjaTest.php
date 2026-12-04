<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocio\PedidosFechados;
use Tests\V3\Negocios\Tiendas;

beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-11-18 12:00', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

/** @param list<array{0: string, 1: int}> $pedidos [estado, hace cuántos minutos] */
function franjaDelPanelCon(array $pedidos): TestResponse
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $comprador = PedidosFechados::comprador();

    foreach ($pedidos as [$estado, $haceMinutos]) {
        PedidosFechados::crear($negocio, $comprador, now()->subMinutes($haceMinutos), $estado);
    }

    Sanctum::actingAs($dueno);

    return test()->getJson('/v1/negocio/me')->assertOk();
}

function minutosDeEspera(TestResponse $r): int
{
    return (int) round(abs(now()->diffInMinutes(Carbon::parse($r->json('stats.espera_desde')))));
}

it('la ficha dice desde cuándo espera el más viejo sin aceptar', function () {
    $r = franjaDelPanelCon([[PedidosFechados::NUEVO, 40], [PedidosFechados::NUEVO, 12], [PedidosFechados::ACEPTADO, 90]]);

    // El de hace 40 minutos y no el de 12: es el que se pone rojo primero.
    expect($r->json('stats.nuevos'))->toBe(2)->and(minutosDeEspera($r))->toBe(40);
});

it('el pedido ya aceptado no cuenta para la espera', function () {
    $r = franjaDelPanelCon([[PedidosFechados::ACEPTADO, 90], [PedidosFechados::NUEVO, 5]]);

    expect($r->json('stats.nuevos'))->toBe(1)->and(minutosDeEspera($r))->toBe(5);
});

it('sin pedidos sin aceptar no hay nada que contar', function () {
    $r = franjaDelPanelCon([[PedidosFechados::ACEPTADO, 30], [PedidosFechados::CANCELADO, 200]]);

    // `null` y no una fecha cualquiera: con fecha la franja se pintaría sin nadie esperando.
    expect($r->json('stats.nuevos'))->toBe(0)->and($r->json('stats.espera_desde'))->toBeNull();
});
