<?php

declare(strict_types=1);

// Las metas salen de Ajustes y el avance de los mismos reportes; sin metas no se inventa nada.

use App\Services\Ajustes;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('sin metas definidas responde la lista vacía', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/reports-metas')->assertOk()
        ->assertJsonPath('metas', [])
        ->assertJsonStructure(['mes', 'dias_transcurridos', 'dias_mes', 'metas']);
});

it('con metas, dice el avance y si al ritmo del mes se llega', function () {
    Ajustes::guardar(['metas.pedidos_mes' => 300, 'metas.a_tiempo' => 0.9], null);
    Sanctum::actingAs(Personas::con(4));

    $metas = collect($this->getJson('/v1/admin/reports-metas')->assertOk()->json('metas'))->keyBy('clave');

    expect($metas->keys()->all())->toBe(['pedidos', 'a_tiempo'])
        ->and($metas['pedidos']['meta'])->toBe(300)
        ->and($metas['a_tiempo']['meta'])->toEqual(90)
        ->and($metas['pedidos'])->toHaveKeys(['actual', 'proyeccion', 'avance', 'llega']);
});

it('un cliente de la app no ve las metas', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->getJson('/v1/admin/reports-metas')->assertForbidden();
});
