<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

it('el panel de productos vuelve a contar lo vendido de cada producto', function () {
    $e = Pedidos::armar();
    $id = Flota::despachado($e, null, 3);
    Flota::entregar($e, $id, $e->domi);

    Sanctum::actingAs(Personas::con(4));
    $filas = collect($this->getJson("/v1/admin/products?business_id={$e->negocio->id}&page=1")->assertOk()->json('data'));

    expect((int) $filas->firstWhere('products_id', $e->arroz->product_id)['sold'])->toBe(3)
        ->and((int) $filas->firstWhere('products_id', $e->queso->product_id)['sold'])->toBe(0);
});

it('la poda de la auditoría no intenta borrar en la V3, donde es inmutable', function () {
    $this->artisan('auditoria:podar')->expectsOutputToContain('es inmutable')->assertSuccessful();
});
