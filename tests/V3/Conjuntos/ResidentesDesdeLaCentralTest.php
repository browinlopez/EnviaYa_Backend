<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

function direccionDe($vecino, int $complexId): int
{
    return (int) DB::table('user_addresses')->where('user_id', $vecino->getKey())
        ->where('complex_id', $complexId)->max('id');
}

it('lista los residentes con lo pendiente primero y cuenta por estado', function () {
    $c = Conjunto::armar();
    $c->vecino('1', '101');
    $c->vecino('2', '201', confirmado: false);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson("/v1/admin/complexes/{$c->id}/residents")->assertOk();

    expect($r->json('data.0.residency_state'))->toBe('pendiente')
        ->and($r->json('resumen.pendiente'))->toBe(1)
        ->and($r->json('resumen.confirmada'))->toBe(1)
        ->and($r->json('tiene_administrador'))->toBeTrue();

    $this->getJson("/v1/admin/complexes/{$c->id}/residents?estado=confirmada")
        ->assertOk()->assertJsonCount(1, 'data');

    $fila = collect($this->getJson('/v1/admin/complexes')->assertOk()->json())->firstWhere('complex_id', $c->id);
    expect($fila['pending_residents_count'])->toBe(1);
});

it('la central confirma y rechaza, y queda quién lo hizo', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('3', '301', confirmado: false);
    $central = Personas::con(4);
    Sanctum::actingAs($central);
    $direccion = direccionDe($vecino, $c->id);

    $this->postJson("/v1/admin/complexes/{$c->id}/residents/{$direccion}/confirmar")
        ->assertOk()->assertJsonPath('residency_state', 'confirmada');

    $m = DB::table('complex_unit_memberships')->where('user_id', $vecino->getKey())->whereNull('ended_at')->first();
    expect($m->confirmation_status)->toBe('confirmed')
        ->and((int) $m->reviewed_by)->toBe((int) $central->getKey());

    $this->postJson("/v1/admin/complexes/{$c->id}/residents/{$direccion}/rechazar")
        ->assertOk()->assertJsonPath('residency_state', 'rechazada');
});

it('no decide sobre la dirección de otro conjunto', function () {
    $a = Conjunto::armar();
    $b = Conjunto::armar();
    $vecino = $b->vecino('1', '101', confirmado: false);
    Sanctum::actingAs(Personas::con(4));

    $this->postJson("/v1/admin/complexes/{$a->id}/residents/".direccionDe($vecino, $b->id).'/confirmar')
        ->assertNotFound();
});

it('quien no es del panel no confirma', function () {
    $c = Conjunto::armar();
    $vecino = $c->vecino('1', '101', confirmado: false);
    Sanctum::actingAs(Personas::con(1));

    $this->postJson("/v1/admin/complexes/{$c->id}/residents/".direccionDe($vecino, $c->id).'/confirmar')
        ->assertForbidden();
});
