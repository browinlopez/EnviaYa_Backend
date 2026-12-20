<?php

declare(strict_types=1);

use App\Mail\VerifyEmailCustomMail;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

// Registra y devuelve [clave de espera, token del enlace del correo].
function registrarConEspera(string $email): array
{
    Mail::fake();

    $espera = (string) test()->postJson('/v1/register', [
        'name' => 'Vecina Que Espera',
        'email' => $email,
        'password' => 'secreta123',
        'consentimiento' => true,
    ])->assertCreated()->json('espera');

    $enlace = null;
    Mail::assertSent(VerifyEmailCustomMail::class, function (VerifyEmailCustomMail $m) use (&$enlace) {
        $enlace = $m->actionUrl;

        return true;
    });
    parse_str((string) parse_url((string) $enlace, PHP_URL_QUERY), $query);

    return [$espera, (string) $query['token']];
}

it('mientras no verifica, la espera dice que no y no da sesión', function () {
    [$espera] = registrarConEspera('espera-1@pruebas.vecipaya.com');

    expect(strlen($espera))->toBe(48);
    $this->postJson('/v1/register/espera', ['espera' => $espera])
        ->assertOk()
        ->assertExactJson(['verificado' => false]);
});

it('al abrir el enlace, la app entra sola con una sesión y sin la contraseña', function () {
    [$espera, $token] = registrarConEspera('espera-2@pruebas.vecipaya.com');

    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    $r = $this->postJson('/v1/register/espera', ['espera' => $espera])
        ->assertOk()
        ->assertJsonPath('verificado', true)
        ->assertJsonPath('user.rol', 1);

    $this->withToken((string) $r->json('token'))->getJson('/v1/profile')->assertOk();
});

it('la clave se canjea una sola vez', function () {
    [$espera, $token] = registrarConEspera('espera-3@pruebas.vecipaya.com');
    $this->get('/verify-email?token='.$token);

    $this->postJson('/v1/register/espera', ['espera' => $espera])->assertOk();
    $this->postJson('/v1/register/espera', ['espera' => $espera])
        ->assertStatus(410)
        ->assertJsonPath('reason', 'espera_caducada');

    expect(User::where('email', 'espera-3@pruebas.vecipaya.com')->first()->tokens()->count())->toBe(1);
});

it('una clave inventada o vencida no sirve', function () {
    [$espera, $token] = registrarConEspera('espera-4@pruebas.vecipaya.com');
    $this->get('/verify-email?token='.$token);

    $this->postJson('/v1/register/espera', ['espera' => str_repeat('a', 48)])->assertStatus(410);

    $this->travel(25)->hours();
    $this->postJson('/v1/register/espera', ['espera' => $espera])->assertStatus(410);
});

it('una cuenta deshabilitada no entra aunque haya verificado', function () {
    [$espera, $token] = registrarConEspera('espera-5@pruebas.vecipaya.com');
    $this->get('/verify-email?token='.$token);
    User::where('email', 'espera-5@pruebas.vecipaya.com')->firstOrFail()->update(['state' => false]);

    $this->postJson('/v1/register/espera', ['espera' => $espera])
        ->assertForbidden()
        ->assertJsonPath('reason', 'account_disabled');
});
