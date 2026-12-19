<?php

declare(strict_types=1);

use App\Models\User;
use App\Notifications\RestablecerContrasena;
use Illuminate\Mail\Markdown;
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

    Notification::assertSentTo($user, RestablecerContrasena::class);
});

test('reset password screen can be rendered', function () {
    $this->withoutVite();

    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, RestablecerContrasena::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, RestablecerContrasena::class, function ($notification) use ($user) {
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
        ->assertSee('logotipo-blanco.png', false)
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

test('el correo para cambiar la contraseña va en español, con su texto y no el de bienvenida', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->postJson('/v1/forgot-password', ['email' => $user->email])->assertOk();

    Notification::assertSentTo($user, RestablecerContrasena::class, function ($notification) use ($user) {
        $correo = $notification->toMail($user);
        $html = (string) $correo->render();
        $texto = (string) app(Markdown::class)->renderText($correo->markdown, $correo->data());

        expect($correo->subject)->toBe('Restablece tu contraseña de VeciPa’Ya')
            ->and($html)->toContain('Crea tu contraseña nueva')
            ->and($html)->toContain('/reset-password/'.$notification->token)
            ->and($html)->toContain('Todos los derechos reservados')
            ->and($html)->not->toContain('Bienvenido')
            ->and($html)->not->toContain('Verificar mi cuenta')
            ->and($texto)->toContain('Todos los derechos reservados')
            ->and($texto)->not->toContain('All rights reserved');

        return true;
    });
});
