<?php

declare(strict_types=1);

use App\Services\Identidad\RolesDelUsuario;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;
use Tests\V3\Identidad\Personas;

// Sin `created_at` el panel no podía decir desde cuándo está cada uno en VeciPa'Ya.

beforeEach(fn () => Sanctum::actingAs(Personas::con(RolesDelUsuario::ADMIN)));

it('usuarios, propietarios y domiciliarios llegan con su fecha de registro', function () {
    $duena = Personas::con(RolesDelUsuario::NEGOCIO);
    $domi = Personas::con(RolesDelUsuario::DOMICILIARIO);

    $usuarios = collect($this->getJson('/v1/admin/users?per_page=100&sort=created_at&dir=desc')->assertOk()->json('data'));
    expect($usuarios->firstWhere('user_id', $domi->getKey())['created_at'] ?? null)->not->toBeNull();

    $propietarios = collect($this->getJson('/v1/admin/owners')->assertOk()->json());
    expect($propietarios->firstWhere('user_id', $duena->getKey())['created_at'] ?? null)->not->toBeNull();

    $domis = collect($this->getJson('/v1/admin/domiciliaries')->assertOk()->json());
    expect($domis->firstWhere('user_id', $domi->getKey())['created_at'] ?? null)->not->toBeNull();
});

it('los conjuntos llegan con su fecha de alta', function () {
    $c = Conjunto::armar();

    $fila = collect($this->getJson('/v1/admin/complexes')->assertOk()->json())->firstWhere('complex_id', $c->id);

    expect($fila['created_at'] ?? null)->not->toBeNull();
});
