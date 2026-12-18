<?php

declare(strict_types=1);

// Cada cliente cuenta en el mes de su primera compra; lo que no ha llegado queda sin dato.

use App\Services\Reportes\CohortesDeClientes;
use Carbon\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('arma las cohortes por mes de primera compra y su regreso', function () {
    $r = CohortesDeClientes::armar([
        [1, '2026-10-01'], [1, '2026-11-01'],
        [2, '2026-10-01'],
        [3, '2026-11-01'], [3, '2026-12-01'],
        [4, '2026-12-01'],
    ], Carbon::parse('2026-12-17'));

    $c = collect($r['cohortes'])->keyBy('mes');

    expect($r['cohortes'])->toHaveCount(6)
        ->and($c['2026-07-01']['clientes'])->toBe(0)
        ->and($c['2026-10-01']['clientes'])->toBe(2)
        ->and($c['2026-10-01']['vuelven'])->toEqual([50, 0, null])
        ->and($c['2026-11-01']['clientes'])->toBe(1)
        ->and($c['2026-11-01']['vuelven'])->toEqual([100, null, null])
        ->and($c['2026-12-01']['clientes'])->toBe(1);
});

it('la ruta cuenta las ventas entregadas de la app', function () {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e, null, 1), $e->domi);

    Sanctum::actingAs(Personas::con(4));
    $r = $this->getJson('/v1/admin/reports-cohortes')->assertOk()->json();

    expect(collect($r['cohortes'])->last()['clientes'])->toBeGreaterThanOrEqual(1);
});

it('un cliente de la app no ve las cohortes', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/reports-cohortes')->assertForbidden();
});
