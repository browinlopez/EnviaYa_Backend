<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('el panel ve las finanzas de solo lectura de un negocio: caja, fiado, gastos y margen', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/businesses', [
        'name' => 'Tienda Finanzas', 'type' => 1,
    ])->assertCreated()->json('busines_id');

    $r = $this->getJson("/v1/admin/businesses/{$id}/finanzas")->assertOk();

    // La forma del contrato: cuatro bloques y el periodo. Un negocio recién
    // nacido no tiene caja ni fiado ni gastos, y su margen es cero; lo que se
    // verifica acá es que la pantalla recibe la estructura completa sin romper.
    $r->assertJsonStructure([
        'caja' => ['sesion_abierta', 'cierres'],
        'fiado' => ['total', 'deudores', 'lista'],
        'gastos' => ['total_mensual', 'lista'],
        'margen' => ['ventas', 'costo', 'margen_bruto', 'comision_plataforma', 'tasa_comision'],
        'periodo' => ['desde', 'hasta', 'dias'],
    ]);

    expect($r->json('caja.sesion_abierta'))->toBeNull()
        ->and((float) $r->json('fiado.total'))->toBe(0.0)
        ->and((float) $r->json('gastos.total_mensual'))->toBe(0.0)
        ->and((float) $r->json('margen.ventas'))->toBe(0.0)
        ->and($r->json('periodo.dias'))->toBe(30);
});

it('el periodo del margen respeta el parametro days, acotado a un rango sano', function () {
    Sanctum::actingAs(Personas::con(4));

    $id = $this->postJson('/v1/admin/businesses', [
        'name' => 'Tienda Periodo', 'type' => 1,
    ])->assertCreated()->json('busines_id');

    $this->getJson("/v1/admin/businesses/{$id}/finanzas?days=7")
        ->assertOk()->assertJsonPath('periodo.dias', 7);

    // Fuera de rango se recorta: 0 sube a 1, lo gigante baja a 365.
    $this->getJson("/v1/admin/businesses/{$id}/finanzas?days=0")
        ->assertOk()->assertJsonPath('periodo.dias', 1);
    $this->getJson("/v1/admin/businesses/{$id}/finanzas?days=9999")
        ->assertOk()->assertJsonPath('periodo.dias', 365);
});

it('un negocio que no existe responde 404', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/businesses/99999999/finanzas')->assertNotFound();
});
