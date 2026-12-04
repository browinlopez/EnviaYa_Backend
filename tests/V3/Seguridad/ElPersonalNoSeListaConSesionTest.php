<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// `GET /v1/users` daba el correo del personal a cualquier sesión; esto dice por qué no vuelve.

function unCompradorSinModulos(): User
{
    return Personas::con(1);
}

it('un comprador con sesion ya no puede listar el personal', function () {
    Sanctum::actingAs(unCompradorSinModulos());

    $r = $this->getJson('/v1/users');

    expect($r->status())->toBe(404);

    // Lo que delata la fuga es el correo en el cuerpo, no el código ni el verbo.
    expect($r->getContent())->not->toContain('@');
});

it('CONTROL: esa misma sesion si llega a una ruta que existe', function () {
    // Sin esto el 404 de arriba podría ser una sesión rota y no una ruta retirada.
    Sanctum::actingAs(unCompradorSinModulos());

    $this->getJson('/v1/profile')->assertStatus(200);
});

it('el listado que si existe sigue pidiendo el modulo de usuarios', function () {
    // Retirar la ruta de más no debe haber abierto la del panel.
    Sanctum::actingAs(unCompradorSinModulos());

    $r = $this->getJson('/v1/admin/users');

    expect($r->status())->toBeIn([401, 403]);
    expect($r->getContent())->not->toContain('@');
});
