<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;
use Tests\V3\Panel\FechasDelPanel;
use Tests\V3\Ventas\Pedidos;

it('usuarios: el de otra fecha de alta no sale en la lista ni en el resumen', function () {
    $nuevo = Personas::con(1);
    $viejo = Personas::con(1);
    DB::table('users')->where('id', $viejo->getKey())->update(['created_at' => FechasDelPanel::FUERA]);
    Sanctum::actingAs(Personas::con(4));

    $r = $this->getJson('/v1/admin/users?page=1&per_page=200&'.FechasDelPanel::hoy())->assertOk();
    $ids = collect($r->json('data'))->pluck('user_id');

    expect($ids)->toContain($nuevo->getKey())->not->toContain($viejo->getKey())
        ->and($r->json('summary.total'))->toBe($r->json('meta.total'));

    $todo = $this->getJson('/v1/admin/users?page=1&per_page=200')->assertOk();
    expect($todo->json('summary.total'))->toBeGreaterThan($r->json('summary.total'));
});

it('negocios y propietarios: el dado de alta en otra fecha no sale', function () {
    $nuevo = Pedidos::armar();
    $viejo = Pedidos::armar();
    DB::table('businesses')->where('id', $viejo->negocio->id)->update(['created_at' => FechasDelPanel::FUERA]);
    DB::table('users')->where('id', $viejo->dueno->getKey())->update(['created_at' => FechasDelPanel::FUERA]);
    Sanctum::actingAs(Personas::con(4));

    $negocios = collect($this->getJson('/v1/admin/businesses?'.FechasDelPanel::hoy())->assertOk()->json())->pluck('busines_id');
    expect($negocios)->toContain($nuevo->negocio->id)->not->toContain($viejo->negocio->id);

    $duenos = collect($this->getJson('/v1/admin/owners?'.FechasDelPanel::hoy())->assertOk()->json())->pluck('user_id');
    expect($duenos)->toContain($nuevo->dueno->getKey())->not->toContain($viejo->dueno->getKey());

    // Sin fechas sigue saliendo todo, como antes.
    expect(collect($this->getJson('/v1/admin/businesses')->json())->pluck('busines_id'))->toContain($viejo->negocio->id);
});

it('conjuntos: el creado en otra fecha no sale', function () {
    $nuevo = Conjunto::armar();
    $viejo = Conjunto::armar(['created_at' => FechasDelPanel::FUERA]);
    Sanctum::actingAs(Personas::con(4));

    $ids = collect($this->getJson('/v1/admin/complexes?'.FechasDelPanel::hoy())->assertOk()->json())->pluck('complex_id');

    expect($ids)->toContain($nuevo->id)->not->toContain($viejo->id);
});

it('una fecha mal escrita contesta 422 y no un error del servidor', function () {
    Sanctum::actingAs(Personas::con(4));

    $this->getJson('/v1/admin/users?desde=15-01-2020&hasta=2020-01-20')->assertStatus(422);
});
