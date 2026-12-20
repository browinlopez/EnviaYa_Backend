<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

function registro(array $extra = []): array
{
    return $extra + [
        'name' => 'Ana Pérez', 'email' => 'v3-'.Str::lower(Str::random(10)).'@pruebas.vecipaya.com',
        'password' => 'ClaveDePrueba1', 'phone' => '3001234567',
    ];
}

beforeEach(fn () => Mail::fake());

it('sin la casilla, a la app vieja se le dice que actualice y no se crea la cuenta', function () {
    $datos = registro();

    $r = $this->postJson('/v1/register', $datos)->assertStatus(422)->assertJsonValidationErrors('consentimiento');

    expect($r->json('errors.consentimiento.0'))->toContain('Actualizala desde la tienda de aplicaciones')
        ->and(User::where('email', $datos['email'])->exists())->toBeFalse();
});

it('un consentimiento en false se rechaza, con el mensaje en español', function () {
    $datos = registro(['consentimiento' => false]);

    $this->postJson('/v1/register', $datos)->assertStatus(422)
        ->assertJsonPath('errors.consentimiento.0', 'Falta la autorizacion de tratamiento de datos.');

    expect(User::where('email', $datos['email'])->exists())->toBeFalse();
});

it('con el consentimiento queda la constancia: la hora del servidor, la versión y la IP', function () {
    $datos = registro(['consentimiento' => true, 'politica_version' => '2026-09', 'policy_accepted_at' => '2001-01-01 00:00:00']);

    $this->postJson('/v1/register', $datos)->assertCreated();

    $usuario = User::where('email', $datos['email'])->firstOrFail();
    expect($usuario->policy_accepted_at)->not->toBeNull()
        ->and($usuario->policy_accepted_at->year)->toBe(now()->year)
        ->and($usuario->policy_version)->toBe('2026-09')
        ->and($usuario->policy_ip)->not->toBeNull();
});
