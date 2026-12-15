<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;

// Restablecer la clave por correo es la puerta de atrás de cualquier cuenta.
test('reset password link screen can be rendered', function () {
    $this->withoutVite();

    $response = $this->get('/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    $this->withoutVite();

    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertOk()
            ->assertSee('¡Contraseña cambiada!')
            ->assertSee('Vuelve a la aplicación', false);

        return true;
    });
});

test('la página para crear la contraseña nueva está en español y con la marca, sin Laravel', function () {
    $user = User::factory()->create();
    $token = Password::createToken($user);

    $this->get('/reset-password/'.$token.'?email='.urlencode($user->email))
        ->assertOk()
        ->assertSee('Crea tu contraseña nueva')
        ->assertSee('Repite la contraseña nueva')
        ->assertSee('Guardar contraseña')
        ->assertSee('logotipo.png', false)
        ->assertDontSee('Reset Password')
        ->assertDontSee('Confirm Password');
});

test('un enlace vencido vuelve a la página con el aviso en español', function () {
    $user = User::factory()->create();

    $this->from('/reset-password/viejo')->post('/reset-password', [
        'token' => 'viejo', 'email' => $user->email, 'password' => 'clave-nueva-1', 'password_confirmation' => 'clave-nueva-1',
    ])->assertRedirect('/reset-password/viejo')
        ->assertSessionHasErrors(['email' => 'El enlace para cambiar la contraseña ya no es válido. Pide uno nuevo.']);
});
