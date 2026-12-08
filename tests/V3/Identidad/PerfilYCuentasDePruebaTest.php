<?php

declare(strict_types=1);

use App\Console\Commands\CuentasDePruebaV3;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

it('la persona corrige su perfil y recibe la misma forma del login', function () {
    $u = Personas::con(1);
    Sanctum::actingAs($u);

    $this->putJson('/v1/users/update', ['name' => 'Vecina Corregida', 'phone' => '3001234567'])
        ->assertOk()
        ->assertJsonPath('name', 'Vecina Corregida')
        ->assertJsonPath('user_id', $u->getKey())
        ->assertJsonPath('rol', 1);

    $otro = Personas::con(1);
    $this->putJson('/v1/users/update', ['email' => $otro->email, 'current_password' => Personas::CLAVE])
        ->assertUnprocessable();
});

it('las cuentas de prueba salen una por rol, con la clave del entorno, y repetir no duplica', function () {
    config(['database.v3_clave_de_prueba' => 'una-clave-de-prueba-larga']);

    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();
    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    foreach (CuentasDePruebaV3::CUENTAS as $email => [, $rol]) {
        expect(User::where('email', $email)->count())->toBe(1);
        $this->postJson('/v1/login', ['email' => $email, 'password' => 'una-clave-de-prueba-larga'])
            ->assertOk()->assertJsonPath('user.rol', $rol);
    }
});

it('la cuenta del negocio se llama como lo que es: dueño de negocio, no tendero', function () {
    config(['database.v3_clave_de_prueba' => 'una-clave-de-prueba-larga']);

    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    expect(User::where('email', 'negocio@vecipaya.test')->value('name'))->toBe('Dueño Prueba');
    foreach (array_keys(CuentasDePruebaV3::CUENTAS) as $email) {
        expect(User::where('email', $email)->value('name'))->not->toContain('Tendero');
    }
});

it('el conjunto de prueba trae torres y apartamentos para elegir, sin duplicarlos', function () {
    config(['database.v3_clave_de_prueba' => 'una-clave-de-prueba-larga']);

    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();
    $this->artisan('v3:cuentas-de-prueba')->assertSuccessful();

    $conjunto = (int) DB::table('residential_complexes')->where('name', CuentasDePruebaV3::CONJUNTO)->value('id');
    Sanctum::actingAs(User::where('email', 'comprador@vecipaya.test')->firstOrFail());

    $this->getJson("/v1/complexes/{$conjunto}/towers")
        ->assertOk()
        ->assertJsonPath('data.towers.0.code', '1')
        ->assertJsonPath('data.towers.1.units', ['301', '302', '401', '402']);
    expect(DB::table('complex_units')->where('complex_id', $conjunto)->count())->toBe(8);
});

it('sin clave en el entorno las cuentas de prueba no se crean', function () {
    config(['database.v3_clave_de_prueba' => null]);

    $this->artisan('v3:cuentas-de-prueba')->assertFailed();
});
