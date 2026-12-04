<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;

// Los tokens de Sanctum no caducan solos: apagar la cuenta tiene que valer en todo el API.

function tokenDe(User $usuario): string
{
    return $usuario->createToken('app')->plainTextToken;
}

test('una cuenta deshabilitada recibe 403 account_disabled con su token de siempre', function () {
    $usuario = User::factory()->create();
    $token = tokenDe($usuario);

    $this->withToken($token)->getJson('/v1/profile')->assertOk();

    $usuario->forceFill(['state' => 0])->save();
    app('auth')->forgetGuards();

    $this->withToken($token)->getJson('/v1/profile')
        ->assertStatus(403)
        ->assertJsonPath('reason', 'account_disabled');
});

test('el token con el que pidio queda borrado', function () {
    $usuario = User::factory()->create(['state' => 0]);
    tokenDe($usuario);
    $token = tokenDe($usuario);

    $this->withToken($token)->getJson('/v1/profile')->assertStatus(403);

    // Solo el que se usó: el otro teléfono se cae en su propia petición.
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $usuario->user_id)->count())->toBe(1);

    // Aunque se rehabilite, hay que volver a iniciar sesión.
    $usuario->forceFill(['state' => 1])->save();
    app('auth')->forgetGuards();
    $this->withToken($token)->getJson('/v1/profile')->assertStatus(401);
});

test('aplica tambien a los paneles con su propia puerta (negocio, admin)', function () {
    $usuario = Personas::con(4);
    $usuario->forceFill(['state' => 0])->save();
    $token = tokenDe($usuario);

    $this->withToken($token)->getJson('/v1/admin/users')
        ->assertStatus(403)
        ->assertJsonPath('reason', 'account_disabled');
});

test('cerrar sesion sigue funcionando con la cuenta deshabilitada', function () {
    $usuario = User::factory()->create(['state' => 0]);
    $token = tokenDe($usuario);

    $this->withToken($token)->postJson('/v1/logout')->assertOk();
    expect(DB::table('personal_access_tokens')->where('tokenable_id', $usuario->user_id)->count())->toBe(0);
});

test('las rutas publicas no se ven afectadas: el login sigue explicando el motivo', function () {
    User::factory()->create([
        'email' => 'apagada@ejemplo.test',
        'password' => bcrypt('Secreta-123'),
        'state' => 0,
    ]);

    $this->postJson('/v1/login', ['email' => 'apagada@ejemplo.test', 'password' => 'Secreta-123'])
        ->assertStatus(403)
        ->assertJsonPath('reason', 'account_disabled');
});
