<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Conjuntos\Conjunto;

function celadorNuevo(Conjunto $c): User
{
    Sanctum::actingAs($c->dueno);
    $correo = 'v3-'.Str::lower(Str::random(8)).'@vecipaya.test';
    test()->postJson('/v1/conjunto/celadores', [
        'name' => 'Pedro Vigilante', 'email' => $correo, 'password' => 'ClaveDePrueba1*', 'must_change_password' => false,
    ])->assertCreated();

    return User::where('email', $correo)->firstOrFail();
}

it('un conjunto desactivado deja afuera a su personal en la siguiente petición', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/me')->assertOk();

    DB::table('residential_complexes')->where('id', $c->id)->update(['status' => 0]);

    $this->getJson('/v1/conjunto/me')->assertForbidden();
    $this->getJson('/v1/conjunto/reportes')->assertForbidden();
    Sanctum::actingAs($c->celador);
    $this->postJson('/v1/conjunto/porteria/visitantes', ['kind' => 'visitante', 'visitor_name' => 'Ana'])->assertForbidden();

    expect(DB::table('complex_entries')->where('complex_id', $c->id)->count())->toBe(0);
});

it('una cuenta deshabilitada no sigue usando la portería con su token', function () {
    $c = Conjunto::armar();
    $c->enTurno();
    $this->getJson('/v1/conjunto/porteria/entradas')->assertOk();

    DB::table('users')->where('id', $c->celador->getKey())->update(['status' => 0]);
    Sanctum::actingAs($c->celador->fresh());

    $this->getJson('/v1/conjunto/porteria/entradas')->assertForbidden();
});

it('desactivar un celador le quita el acceso y le cierra todas las sesiones', function () {
    $c = Conjunto::armar();
    $c->celador->createToken('panel');
    $c->celador->createToken('celular');
    $ficha = DB::table('complex_staff')->where('user_id', $c->celador->getKey())->value('id');

    Sanctum::actingAs($c->dueno);
    $this->putJson("/v1/conjunto/celadores/{$ficha}", ['state' => false])->assertOk();

    expect($c->celador->tokens()->count())->toBe(0);
    Sanctum::actingAs($c->celador->fresh());
    $this->getJson('/v1/conjunto/porteria/entradas')->assertForbidden();
    $this->postJson('/v1/conjunto/porteria/verificar', ['document' => '123'])->assertForbidden();
});

it('el celador recién creado sale con la clave provisional, aunque el alta diga lo contrario', function () {
    $celador = celadorNuevo(Conjunto::armar());

    expect($celador->must_change_password)->toBeTrue();
    $this->postJson('/v1/login', ['email' => $celador->email, 'password' => 'ClaveDePrueba1*'])->assertOk()
        ->assertJsonPath('user.must_change_password', true);
});

it('con la clave provisional la portería responde 403 con el motivo; perfil y conjunto siguen abiertos', function () {
    $celador = celadorNuevo(Conjunto::armar());
    Sanctum::actingAs($celador);

    foreach (['/v1/conjunto/porteria/entradas', '/v1/conjunto/porteria/adentro', '/v1/conjunto/resumen'] as $ruta) {
        $this->getJson($ruta)->assertForbidden()->assertJsonPath('reason', 'must_change_password');
    }
    $this->getJson('/v1/conjunto/me')->assertOk();
});

it('cambiar la clave apaga la marca y abre la portería', function () {
    $celador = celadorNuevo(Conjunto::armar());
    Sanctum::actingAs($celador);

    $this->putJson('/v1/users/password', [
        'current_password' => 'ClaveDePrueba1*', 'password' => 'MiClavePropia9#', 'password_confirmation' => 'MiClavePropia9#',
    ])->assertOk();

    expect($celador->fresh()->must_change_password)->toBeFalse();
    Sanctum::actingAs($celador->fresh());
    $this->getJson('/v1/conjunto/porteria/entradas')->assertOk();
});

it('restablecer la clave de un celador la vuelve provisional y cierra sus sesiones', function () {
    $c = Conjunto::armar();
    $c->celador->createToken('auth_token');
    $ficha = DB::table('complex_staff')->where('user_id', $c->celador->getKey())->value('id');

    Sanctum::actingAs($c->dueno);
    $this->putJson("/v1/conjunto/celadores/{$ficha}", ['password' => 'OtraClave123*'])->assertOk();

    $celador = $c->celador->fresh();
    expect($celador->must_change_password)->toBeTrue()
        ->and(Hash::check('OtraClave123*', $celador->password))->toBeTrue()
        ->and($celador->tokens()->count())->toBe(0);
});

it('la marca no bloquea al administrador del conjunto', function () {
    $c = Conjunto::armar();
    $c->dueno->forceFill(['must_change_password' => true])->save();
    Sanctum::actingAs($c->dueno->fresh());

    $this->getJson('/v1/conjunto/celadores')->assertOk();
});

it('una fecha que no es fecha en los reportes o en el libro responde 422 y no 500', function () {
    $c = Conjunto::armar();
    Sanctum::actingAs($c->dueno);
    $this->getJson('/v1/conjunto/reportes?desde=no-es-fecha')->assertStatus(422);

    $c->enTurno();
    $this->getJson('/v1/conjunto/porteria/entradas?desde=no-es-fecha')->assertStatus(422);
});
