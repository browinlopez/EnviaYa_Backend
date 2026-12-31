<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Negocio\PedidosFechados;
use Tests\V3\Negocios\Tiendas;

beforeEach(fn () => Carbon::setTestNow(Carbon::parse('2026-11-18 12:00', 'America/Bogota')));

afterEach(fn () => Carbon::setTestNow());

// Cuatro pedidos sin aceptar: de hoy, de hace dos meses y dos programados (para hoy y mañana).
/** @return array{0: User, 1: array<string, int>} */
function tableroConPedidosEnElTiempo(): array
{
    [$dueno, $negocio] = Tiendas::conDueno();
    $comprador = PedidosFechados::comprador();
    $pedido = fn (Carbon $hecho, ?Carbon $programado = null) => PedidosFechados::crear(
        $negocio, $comprador, $hecho, PedidosFechados::NUEVO, $programado,
    );

    return [$dueno, [
        'hoy' => $pedido(now()),
        'viejo' => $pedido(now()->subMonths(2)),
        'programadoHoy' => $pedido(now()->subDays(3), now()->setTime(18, 0)),
        'programadoManana' => $pedido(now(), now()->addDay()->setTime(12, 0)),
    ]];
}

/** @return list<int> */
function idsDelTablero(User $dueno, string $consulta = ''): array
{
    Sanctum::actingAs($dueno);

    return collect(test()->getJson('/v1/negocio/pedidos'.$consulta)->assertOk()->json('orders'))
        ->pluck('order_id')->all();
}

it('con periodo hoy no sale el pedido abierto de hace dos meses, y de otros días solo lo programado para hoy', function () {
    [$dueno, $p] = tableroConPedidosEnElTiempo();

    expect(idsDelTablero($dueno, '?periodo=hoy'))->toContain($p['hoy'], $p['programadoHoy'])
        ->not->toContain($p['viejo'])->not->toContain($p['programadoManana']);
});

it('sin periodo, como siempre: todo lo abierto', function () {
    [$dueno, $p] = tableroConPedidosEnElTiempo();

    expect(idsDelTablero($dueno))->toContain($p['hoy'], $p['viejo'], $p['programadoHoy'], $p['programadoManana']);
});

it('un rango a mano trae lo programado para esos días; un periodo o un rango imposibles se rechazan', function () {
    [$dueno, $p] = tableroConPedidosEnElTiempo();
    $manana = now()->addDay()->toDateString();

    expect(idsDelTablero($dueno, "?desde={$manana}&hasta={$manana}"))->toContain($p['programadoManana'])
        ->not->toContain($p['hoy']);

    $this->getJson('/v1/negocio/pedidos?periodo=siglo')->assertStatus(422);
    $this->getJson('/v1/negocio/pedidos?desde=2026-11-10&hasta=2026-11-01')->assertStatus(422);
});

it('con periodo hoy sale lo aceptado y sin terminar de ayer; en un rango futuro, no', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $deAyer = PedidosFechados::crear($negocio, PedidosFechados::comprador(), now()->subDay(), PedidosFechados::ACEPTADO);

    expect(idsDelTablero($dueno, '?periodo=hoy'))->toContain($deAyer)
        ->and(idsDelTablero($dueno, '?desde='.now()->toDateString()))->toContain($deAyer)
        ->and(idsDelTablero($dueno, '?desde='.now()->addDay()->toDateString()))->not->toContain($deAyer);
});
