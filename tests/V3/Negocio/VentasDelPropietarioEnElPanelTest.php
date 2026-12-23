<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el listado de propietarios suma lo vendido de sus negocios, como el listado de negocios', function () {
    $e = Pedidos::armar();
    $entregado = Flota::despachado($e, null, 2);
    Flota::entregar($e, $entregado, $e->domi);
    Flota::aceptado($e);

    Sanctum::actingAs(Personas::con(4));
    $fila = collect($this->getJson('/v1/admin/owners')->assertOk()->json())
        ->firstWhere('user_id', $e->dueno->getKey());

    expect((float) $fila['revenue'])->toBe(7000.0)
        ->and((float) $fila['businesses'][0]['revenue'])->toBe(7000.0);
});
