<?php

declare(strict_types=1);

use App\Models\Business;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// La bitácora se puede leer por días, contados en hora de Colombia.

function anotarEnBitacora(Business $negocio, string $accion, string $cuandoEnColombia): void
{
    DB::table('business_staff_log')->insert([
        'business_id' => $negocio->id,
        'action' => $accion,
        'method' => 'POST',
        'path' => '/v1/negocio/prueba',
        'status' => 200,
        'created_at' => $cuandoEnColombia.'-05:00',
    ]);
}

function bitacoraConDias(Business $negocio): void
{
    anotarEnBitacora($negocio, 'caja_cerrada', '2026-12-27 23:59:59');
    anotarEnBitacora($negocio, 'venta_mostrador', '2026-12-28 00:00:00');
    anotarEnBitacora($negocio, 'venta_anulada', '2026-12-28 20:30:00');
    // A las 8 p. m. de Colombia ya es el día siguiente en UTC: sigue siendo del 29.
    anotarEnBitacora($negocio, 'horario', '2026-12-29 20:00:00');
    anotarEnBitacora($negocio, 'clientes', '2026-12-30 00:00:01');
}

it('trae solo lo de un día, con el total de ese día', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    bitacoraConDias($negocio);

    Sanctum::actingAs($dueno);
    $respuesta = $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-28&hasta=2026-12-28')->assertOk();

    expect($respuesta->json('total'))->toBe(2)
        ->and(array_column($respuesta->json('data'), 'action'))->toBe(['venta_anulada', 'venta_mostrador']);

    $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-29&hasta=2026-12-29')->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.action', 'horario');
});

it('trae un rango de días y pagina dentro de él', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    bitacoraConDias($negocio);

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-28&hasta=2026-12-29&por_pagina=5')->assertOk()
        ->assertJsonPath('total', 3)->assertJsonCount(3, 'data');

    $pagina2 = $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-28&hasta=2026-12-30&por_pagina=5&pagina=2')
        ->assertOk();
    expect($pagina2->json('total'))->toBe(4)->and($pagina2->json('data'))->toBe([]);

    // Con un solo extremo, el otro queda abierto.
    $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-29')->assertOk()->assertJsonPath('total', 2);
    $this->getJson('/v1/negocio/equipo/bitacora?hasta=2026-12-27')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/v1/negocio/equipo/bitacora')->assertOk()->assertJsonPath('total', 5);
});

it('soporte también filtra la bitácora de una tienda por días', function () {
    [, $negocio] = Tiendas::conDueno();
    bitacoraConDias($negocio);

    Sanctum::actingAs(Personas::con(4));
    $this->getJson("/v1/admin/tiendas/{$negocio->id}/equipo/bitacora?desde=2026-12-30&hasta=2026-12-30")->assertOk()
        ->assertJsonPath('total', 1)->assertJsonPath('data.0.action', 'clientes');
});

it('rechaza fechas mal escritas o un rango al revés', function () {
    [$dueno] = Tiendas::conDueno();

    Sanctum::actingAs($dueno);
    $this->getJson('/v1/negocio/equipo/bitacora?desde=29-12-2026')->assertStatus(422)->assertJsonValidationErrors('desde');
    $this->getJson('/v1/negocio/equipo/bitacora?hasta=2026-12-32')->assertStatus(422)->assertJsonValidationErrors('hasta');
    $this->getJson('/v1/negocio/equipo/bitacora?desde=2026-12-29&hasta=2026-12-28')->assertStatus(422)
        ->assertJsonValidationErrors('hasta');
});
