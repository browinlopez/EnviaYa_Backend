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
    registrar('registro-v3@vecipaya.test');

    $user = User::where('email', 'registro-v3@vecipaya.test')->firstOrFail();

    expect($user->rol)->toBe(1)
        ->and($user->rolesV3())->toBe(['platform:buyer'])
        ->and($user->state)->toBeTrue()
        ->and($user->buyer)->not->toBeNull()
        ->and($user->buyer->buyer_id)->toBeInt()
        ->and($user->buyer->belongs_to_complex)->toBe(0)
        ->and($user->policy_accepted_at)->not->toBeNull();
});

it('el correo de verificación lleva el token y la base solo su huella', function () {
    $token = registrar('huella-v3@vecipaya.test');
    $fila = DB::table('users')->where('email', 'huella-v3@vecipaya.test')->first();

    expect($fila->email_verification_token_hash)->toBe(hash('sha256', $token))
        ->and($fila->email_verification_token_hash)->not->toContain($token)
        ->and(User::find($fila->id)->toArray()['email_verification_token'])->toBeNull();
});

it('verificar compara la huella, deja entrar y reenviar no rompe el primer enlace', function () {
    $token = registrar('verifica-v3@vecipaya.test');

    $this->postJson('/v1/login', ['email' => 'verifica-v3@vecipaya.test', 'password' => 'secreta123'])
        ->assertForbidden();

    // Reenviar con el enlace vigente manda el mismo: el primer correo sigue sirviendo.
    Mail::fake();
    $this->postJson('/v1/resend-verification-email', ['email' => 'verifica-v3@vecipaya.test'])->assertOk();
    Mail::assertSent(VerifyEmailCustomMail::class, fn ($m) => str_contains($m->actionUrl, $token));

    $this->get('/verify-email?token=otro-que-no-es')->assertViewIs('auth.verify-error');
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-success');

    expect(User::where('email', 'verifica-v3@vecipaya.test')->first()->hasVerifiedEmail())->toBeTrue();

    $this->postJson('/v1/login', ['email' => 'verifica-v3@vecipaya.test', 'password' => 'secreta123'])
        ->assertOk()
        ->assertJsonPath('user.rol', 1);
});

it('un enlace vencido no verifica y se renueva con otro token', function () {
    $token = registrar('vence-v3@vecipaya.test');
    DB::table('users')->where('email', 'vence-v3@vecipaya.test')
        ->update(['email_verification_expires_at' => now()->subMinute()]);

    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-error')->assertViewHas('caducado', true);

    // El token sale del vencimiento: el enlace nuevo vence en otro instante y por eso es otro.
    $this->travel(2)->minutes();
    Mail::fake();
    $this->postJson('/v1/resend-verification-email', ['email' => 'vence-v3@vecipaya.test'])->assertOk();
    Mail::assertSent(VerifyEmailCustomMail::class, fn ($m) => ! str_contains($m->actionUrl, $token));
    $this->get('/verify-email?token='.$token)->assertViewIs('auth.verify-error');
});

it('un correo repetido no crea otra cuenta', function () {
    registrar('repetido-v3@vecipaya.test');

    $this->postJson('/v1/register', [
        'name' => 'Otra', 'email' => 'repetido-v3@vecipaya.test', 'password' => 'secreta123', 'consentimiento' => true,
    ])->assertUnprocessable();

    expect(User::where('email', 'repetido-v3@vecipaya.test')->count())->toBe(1);
});
