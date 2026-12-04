<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Sanctum guarda las habilidades del token sin aplicarlas: sin el middleware la huella abre todo.

function cuentaVerificada(int $rol = 1): User
{
    return Personas::con($rol);
}

function tokenDeHuella(User $u): string
{
    Sanctum::actingAs($u);

    return test()->postJson('/v1/biometrico')->assertOk()->json('token');
}

test('activar devuelve un token y el nombre para saludar', function () {
    $u = cuentaVerificada();
    Sanctum::actingAs($u);

    $r = test()->postJson('/v1/biometrico')->assertOk();

    expect($r->json('token'))->toBeString()->not->toBeEmpty();
    expect($r->json('perfil.nombre'))->toBe($u->name);
    // Ni correo ni teléfono en algo que se lee con la pantalla bloqueada.
    expect($r->json('perfil'))->not->toHaveKey('email');
});

test('con la huella se entra sin escribir la contrasena', function () {
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    $r = test()
        ->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1/biometrico/entrar')
        ->assertOk();

    expect($r->json('token'))->toBeString();
    expect($r->json('user.user_id'))->toBe($u->user_id);
});

test('ESA credencial no sirve para nada mas', function () {
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    // Si esto se cae, lo guardado en el teléfono pasa a ser una sesión completa: pedidos, pagos.
    foreach (['/v1/profile', '/v1/users/notifications', '/v1/businesses/index'] as $ruta) {
        test()
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson($ruta)
            ->assertForbidden();
    }
});

test('cerrar sesion NO borra la huella: es justo lo que se pidio', function () {
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    Sanctum::actingAs($u);
    test()->postJson('/v1/logout')->assertOk();
    app('auth')->forgetGuards();

    test()
        ->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1/biometrico/entrar')
        ->assertOk();
});

test('olvidar el telefono si la mata', function () {
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    Sanctum::actingAs($u);
    test()->deleteJson('/v1/biometrico')->assertOk();
    app('auth')->forgetGuards();

    test()
        ->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1/biometrico/entrar')
        ->assertUnauthorized();
});

test('activar otra vez invalida la anterior', function () {
    $u = cuentaVerificada();
    $viejo = tokenDeHuella($u);

    app('auth')->forgetGuards();
    $nuevo = tokenDeHuella($u);
    app('auth')->forgetGuards();

    expect($nuevo)->not->toBe($viejo);

    // El teléfono anterior deja de servir sin que nadie tenga que acordarse.
    test()->withHeader('Authorization', 'Bearer '.$viejo)
        ->postJson('/v1/biometrico/entrar')->assertUnauthorized();
});

test('una cuenta deshabilitada no entra por la huella', function () {
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    $u->update(['state' => 0]);
    app('auth')->forgetGuards();

    // Bloquear desde el panel vale para todas las entradas o para ninguna.
    test()->withHeader('Authorization', 'Bearer '.$token)
        ->postJson('/v1/biometrico/entrar')
        ->assertForbidden()
        ->assertJsonPath('reason', 'account_disabled');
});

test('tampoco sirve en una ruta PUBLICA, que es donde se podia perder', function () {
    // En las rutas sin sesión no corre la autenticación: la búsqueda a mano es la que la acota.
    $u = cuentaVerificada();
    $token = tokenDeHuella($u);

    foreach (['/v1/app/config', '/v1/categories-free?type=1', '/v1/top-businesses-free'] as $ruta) {
        $r = test()
            ->withHeader('Authorization', 'Bearer '.$token)
            ->getJson($ruta);

        expect($r->status())->toBe(403);
        expect($r->json('reason'))->toBe('biometric_token_scope');
    }

    // `test()` es la misma instancia: sin `flushHeaders()` seguiría yendo el token de la huella.
    test()->flushHeaders();
    test()->getJson('/v1/app/config')->assertOk();
});

test('una peticion autenticada busca el token UNA vez, no dos', function () {
    // Antes `personal_access_tokens` se buscaba dos veces en cada ruta con sesión.
    $u = cuentaVerificada();
    $token = $u->createToken('prueba-de-sesion')->plainTextToken;

    // Solo los `select`: Sanctum también escribe `last_used_at`, y eso no es buscar dos veces.
    $veces = 0;
    DB::listen(function ($q) use (&$veces) {
        if (str_contains($q->sql, 'personal_access_tokens')
            && str_starts_with(strtolower(ltrim($q->sql)), 'select')) {
            $veces++;
        }
    });

    test()
        ->withHeader('Authorization', 'Bearer '.$token)
        ->getJson('/v1/profile')
        ->assertOk();

    expect($veces)->toBe(1);
});

test('salir cierra solo la sesion desde la que se sale, no el panel ni el otro telefono', function () {
    $u = cuentaVerificada();
    $telefono = $u->createToken('auth_token')->plainTextToken;
    $u->createToken('auth_token'); // el panel de aliados en el computador

    test()->withHeader('Authorization', 'Bearer '.$telefono)
        ->postJson('/v1/logout')->assertOk();

    expect($u->tokens()->count())->toBe(1);
});
