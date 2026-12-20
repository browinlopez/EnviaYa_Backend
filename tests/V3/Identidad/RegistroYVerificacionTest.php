<?php

declare(strict_types=1);

use App\Mail\VerifyEmailCustomMail;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

function registrar(string $email): string
{
    Mail::fake();

    test()->postJson('/v1/register', [
        'name' => 'Vecina Prueba',
        'email' => $email,
        'password' => 'secreta123',
        'consentimiento' => true,
    ])->assertCreated()->assertJson(['email_enviado' => true]);

    $enlace = null;
    Mail::assertSent(VerifyEmailCustomMail::class, function (VerifyEmailCustomMail $m) use (&$enlace) {
        $enlace = $m->actionUrl;

        return true;
    });

    parse_str((string) parse_url((string) $enlace, PHP_URL_QUERY), $query);

    return (string) $query['token'];
}

it('el registro crea la persona, su comprador y el rol buyer: la app ve rol 1', function () {
    registrar('registro-v3@pruebas.vecipaya.com');

    $user = User::where('email', 'registro-v3@pruebas.vecipaya.com')->firstOrFail();

    expect($user->rol)->toBe(1)
        ->and($user->rolesV3())->toBe(['platform:buyer'])
        ->and($user->state)->toBeTrue()
        ->and($user->buyer)->not->toBeNull()
        ->and($user->buyer->buyer_id)->toBeInt()
        ->and($user->buyer->belongs_to_complex)->toBe(0)
        ->and($user->policy_accepted_at)->not->toBeNull();
});

it('el correo de verificación lleva el token y la base solo su huella', function () {
    $token = registrar('huella-v3@pruebas.vecipaya.com');
    $fila = DB::table('users')->where('email', 'huella-v3@pruebas.vecipaya.com')->first();

    expect($fila->email_verification_token_hash)->toBe(hash('sha256', $token))
        ->and($fila->email_verification_token_hash)->not->toContain($token)
        ->and(User::find($fila->id)->toArray()['email_verification_token'])->toBeNull();
});

it('verificar compara la huella, deja entrar y reenviar no rompe el primer enlace', function () {
    $token = registrar('verifica-v3@pruebas.vecipaya.com');

    $this->postJson('/v1/login', ['email' => 'verifica-v3@pruebas.vecipaya.com', 'password' => 'secreta123'])
        ->assertForbidden();

    // Reenviar con el enlace vigente manda el mismo: el primer correo sigue sirviendo.
    Mail::fake();
    $this->postJson('/v1/resend-verification-email', ['email' => 'verifica-v3@pruebas.vecipaya.com'])->assertOk();
    Mail::assertSent(VerifyEmailCustomMail::class, fn ($m) => str_contains($m->actionUrl, $token));

    $this->get('/verify-email?token=otro-que-no-es')->assertViewIs('auth.verify-error');
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    expect(User::where('email', 'verifica-v3@pruebas.vecipaya.com')->first()->hasVerifiedEmail())->toBeTrue();

    $this->postJson('/v1/login', ['email' => 'verifica-v3@pruebas.vecipaya.com', 'password' => 'secreta123'])
        ->assertOk()
        ->assertJsonPath('user.rol', 1);
});

it('un enlace vencido no verifica y se renueva con otro token', function () {
    $token = registrar('vence-v3@pruebas.vecipaya.com');
    DB::table('users')->where('email', 'vence-v3@pruebas.vecipaya.com')
        ->update(['email_verification_expires_at' => now()->subMinute()]);

    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-error')->assertViewHas('caducado', true);

    // El token sale del vencimiento: el enlace nuevo vence en otro instante y por eso es otro.
    $this->travel(2)->minutes();
    Mail::fake();
    $this->postJson('/v1/resend-verification-email', ['email' => 'vence-v3@pruebas.vecipaya.com'])->assertOk();
    Mail::assertSent(VerifyEmailCustomMail::class, fn ($m) => ! str_contains($m->actionUrl, $token));
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-error');
});

it('un correo repetido no crea otra cuenta', function () {
    registrar('repetido-v3@pruebas.vecipaya.com');

    $this->postJson('/v1/register', [
        'name' => 'Otra', 'email' => 'repetido-v3@pruebas.vecipaya.com', 'password' => 'secreta123', 'consentimiento' => true,
    ])->assertUnprocessable();

    expect(User::where('email', 'repetido-v3@pruebas.vecipaya.com')->count())->toBe(1);
});

it('«Ir a VeciPa’Ya» abre la app en el celular y el sitio en el computador', function () {
    $token = registrar('abre-la-app@pruebas.vecipaya.com');
    $android = 'Mozilla/5.0 (Linux; Android 14; Pixel 8 Pro) AppleWebKit/537.36 Chrome/131.0 Mobile Safari/537.36';
    $iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';
    $pc = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/131.0 Safari/537.36';

    $this->withHeader('User-Agent', $android)->get('/verify-email?token='.$token)
        ->assertViewHas('irA', fn ($a) => str_starts_with($a, 'intent://inicio#Intent;scheme=vecipaya;package=com.browinlopez.EnviaYa;'))
        ->assertSee('la app ya te dejó adentro', false);

    $this->withHeader('User-Agent', $iphone)->get('/verify-email?token='.$token)->assertViewHas('irA', 'vecipaya://');

    $this->withHeader('User-Agent', $pc)->get('/verify-email?token='.$token)
        ->assertViewHas('irA', (string) config('services.sitio.url'))
        ->assertViewHas('enElCelular', false);
});
