<?php

declare(strict_types=1);

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('quien gestiona PQRS ve a qué compañero asignar el caso, sin los correos del equipo', function () {
    $companero = Personas::con(4, ['area' => 'sistema']);
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad']));

    $lista = collect($this->getJson('/v1/admin/pqrs/responsables')->assertOk()->json());
    expect($lista->firstWhere('id', $companero->getKey()))->toBe(['id' => $companero->getKey(), 'name' => $companero->name]);

    $this->getJson('/v1/admin/solicitudes/responsables')->assertOk();
});

it('quien solo consulta PQRS no lista al equipo', function () {
    Sanctum::actingAs(Personas::con(4, ['area' => 'calidad', 'nivel' => 'consulta']));

    $this->getJson('/v1/admin/pqrs/responsables')->assertForbidden();
});
