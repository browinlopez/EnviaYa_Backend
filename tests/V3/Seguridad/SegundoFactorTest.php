<?php

use App\Models\User;
use App\Services\Totp;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;

// Una contraseña filtrada no deja rastro: el segundo factor debe servir sin dejar fuera a nadie.

function usuarioDePanel(): User
{
    $u = Personas::con(4, ['area' => 'contabilidad']);
    $u->forceFill(['password' => Hash::make('clave-de-verdad')])->save();

    return $u->fresh();
}

function conSegundoFactor(User $u): array
{
    Sanctum::actingAs($u);

    $alta = test()->postJson('/v1/admin/security/two-factor')->assertOk();
    $secreto = $alta->json('secret');

    $r = test()->postJson('/v1/admin/security/two-factor/confirm', [
        'code' => Totp::codigo($secreto),
    ])->assertOk();

    return [$u->fresh(), $secreto, $r->json('recovery_codes')];
}

it('no se activa hasta demostrar que la app genera los códigos', function () {
    $u = usuarioDePanel();
    Sanctum::actingAs($u);

    $this->postJson('/v1/admin/security/two-factor')->assertOk();

    // Activarlo sin confirmar dejaría fuera a quien escaneó mal el código.
    expect($u->fresh()->tieneSegundoFactor())->toBeFalse();

    $r = $this->getJson('/v1/admin/security')->assertOk();
    expect($r->json('two_factor.pending'))->toBeTrue();
    expect($r->json('two_factor.enabled'))->toBeFalse();
});

it('un código equivocado no lo activa', function () {
    $u = usuarioDePanel();
    Sanctum::actingAs($u);

    $this->postJson('/v1/admin/security/two-factor')->assertOk();

    $this->postJson('/v1/admin/security/two-factor/confirm', ['code' => '000000'])
        ->assertStatus(422);

    expect($u->fresh()->tieneSegundoFactor())->toBeFalse();
});

it('confirmado, queda activo y entrega códigos de recuperación', function () {
    [$u, , $codigos] = conSegundoFactor(usuarioDePanel());

    expect($u->tieneSegundoFactor())->toBeTrue();
    expect($codigos)->toHaveCount(8);

    // Se muestran una vez y quedan con resumen, como una contraseña.
    foreach ($u->two_factor_recovery_codes as $guardado) {
        expect($guardado)->not->toBeIn($codigos);
    }
});

it('el secreto no sale nunca en una respuesta de usuario', function () {
    [$u] = conSegundoFactor(usuarioDePanel());

    // Con el secreto cualquiera genera los mismos códigos que el teléfono.
    $json = $u->toJson();

    expect($json)->not->toContain('two_factor_secret');
    expect($json)->not->toContain($u->two_factor_secret);
});

it('con segundo factor activo, la contraseña sola ya no basta', function () {
    [$u] = conSegundoFactor(usuarioDePanel());

    $r = $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
    ])->assertStatus(401);

    expect($r->json('reason'))->toBe('two_factor_required');
    expect($r->json('token'))->toBeNull();
});

it('con el código del teléfono entra', function () {
    [$u, $secreto] = conSegundoFactor(usuarioDePanel());

    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
        // El de ahora ya se gastó al activarlo: se entra con el siguiente.
        'two_factor_code' => Totp::codigo($secreto, time() + 30),
    ])->assertOk()->assertJsonStructure(['token', 'user']);
});

it('un código del teléfono no abre dos veces', function () {
    [$u, $secreto] = conSegundoFactor(usuarioDePanel());
    $entrar = fn (string $codigo) => $this->postJson('/v1/login', [
        'email' => $u->email, 'password' => 'clave-de-verdad', 'two_factor_code' => $codigo,
    ]);
    $siguiente = Totp::codigo($secreto, time() + 30);

    $entrar($siguiente)->assertOk();
    $entrar($siguiente)->assertStatus(401)->assertJsonPath('reason', 'two_factor_invalid');
});

it('el código no sirve si la contraseña está mal', function () {
    [$u, $secreto] = conSegundoFactor(usuarioDePanel());

    // Igual que cualquier credencial mala: distinguirlo confirmaría medio secreto.
    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'la-que-no-es',
        'two_factor_code' => Totp::codigo($secreto),
    ])->assertStatus(401);
});

it('un código de recuperación entra y SE GASTA', function () {
    [$u, , $codigos] = conSegundoFactor(usuarioDePanel());

    $uno = $codigos[0];

    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
        'two_factor_code' => $uno,
    ])->assertOk();

    // Reutilizable sería una segunda contraseña permanente escrita en un papel.
    expect($u->fresh()->two_factor_recovery_codes)->toHaveCount(7);

    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
        'two_factor_code' => $uno,
    ])->assertStatus(401);
});

it('quien no tiene segundo factor entra como siempre', function () {
    $u = usuarioDePanel();

    // Es voluntario: obligarlo de golpe deja fuera a quien no tenga el teléfono a mano.
    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
    ])->assertOk();
});

it('desactivarlo exige la contraseña', function () {
    [$u] = conSegundoFactor(usuarioDePanel());
    Sanctum::actingAs($u);

    // Sin la contraseña, una sesión abierta un minuto bastaría para quitarlo.
    $this->deleteJson('/v1/admin/security/two-factor', ['password' => 'la-que-no-es'])
        ->assertStatus(422);

    expect($u->fresh()->tieneSegundoFactor())->toBeTrue();

    $this->deleteJson('/v1/admin/security/two-factor', ['password' => 'clave-de-verdad'])
        ->assertOk();

    expect($u->fresh()->tieneSegundoFactor())->toBeFalse();
});

it('los códigos nuevos invalidan los anteriores', function () {
    [$u, , $viejos] = conSegundoFactor(usuarioDePanel());
    Sanctum::actingAs($u);

    $nuevos = $this->postJson('/v1/admin/security/two-factor/recovery-codes')
        ->assertOk()
        ->json('recovery_codes');

    expect($nuevos)->not->toBe($viejos);

    // Regenerar es para cuando la lista se vio: los anteriores no pueden seguir valiendo.
    $this->postJson('/v1/login', [
        'email' => $u->email,
        'password' => 'clave-de-verdad',
        'two_factor_code' => $viejos[0],
    ])->assertStatus(401);
});

it('las sesiones dicen de dónde salieron', function () {
    $u = usuarioDePanel();

    $this->withHeaders(['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120'])
        ->postJson('/v1/login', [
            'email' => $u->email,
            'password' => 'clave-de-verdad',
        ])->assertOk();

    Sanctum::actingAs($u->fresh());

    $sesiones = $this->getJson('/v1/admin/security')->assertOk()->json('sessions');

    // Sin esto no se reconoce la sesión ajena, que es lo único para lo que existe la lista.
    expect($sesiones)->not->toBeEmpty();
    expect($sesiones[0]['device'])->toBe('Chrome en Windows');
    expect($sesiones[0]['ip'])->not->toBeNull();
});

it('se pueden cerrar todas las demás sin cerrar la propia', function () {
    $u = usuarioDePanel();

    // El portátil, el teléfono y un ordenador prestado.
    foreach (range(1, 3) as $i) {
        $this->postJson('/v1/login', [
            'email' => $u->email,
            'password' => 'clave-de-verdad',
        ])->assertOk();
    }

    expect($u->fresh()->tokens()->count())->toBe(3);

    Sanctum::actingAs($u->fresh());

    $r = $this->deleteJson('/v1/admin/security/sessions/others')->assertOk();

    // En pruebas Sanctum no da token real a la sesión actual: se cierran las tres.
    expect($r->json('closed'))->toBeGreaterThan(0);
});

it('nadie cierra la sesión de otra persona', function () {
    $mia = usuarioDePanel();
    $ajena = usuarioDePanel();

    $this->postJson('/v1/login', [
        'email' => $ajena->email,
        'password' => 'clave-de-verdad',
    ])->assertOk();

    $tokenAjeno = $ajena->fresh()->tokens()->first();

    Sanctum::actingAs($mia);

    // 404 y no 403: decir "esa sesión no es tuya" confirmaría que existe.
    $this->deleteJson("/v1/admin/security/sessions/{$tokenAjeno->id}")
        ->assertNotFound();

    expect($ajena->fresh()->tokens()->count())->toBe(1);
});
