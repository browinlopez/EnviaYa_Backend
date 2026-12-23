<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el listado de negocios cuenta los pedidos entregados, lo vendido sin domicilio y los productos activos', function () {
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);
    Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/businesses')->assertOk()->json())
        ->firstWhere('busines_id', $e->negocio->id);

    expect((int) $fila['orders_count'])->toBe(1)
        ->and((float) $fila['revenue'])->toBe(7000.0)
        ->and((int) $fila['products_count'])->toBe(2);
});
