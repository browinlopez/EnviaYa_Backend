<?php

use App\Models\User;
use App\Notifications\RestablecerContrasena;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Tests\V3\Identidad\Personas;

// Contestaba 200 o 500 según existiera el correo: saber quién tiene cuenta dice dónde compra.

function cuentaDePrueba(string $correo): User
{
    $u = User::factory()->create(['email' => $correo, 'email_verified_at' => now()]);
    Personas::darRol($u, 1);

    return $u->fresh();
}

beforeEach(function () {
    // El limitador vive en la caché: sin limpiarlo la comparación mediría el 429 y no la fuga.
    RateLimiter::clear('forgot-password');
    cache()->flush();
    Notification::fake();
});

it('contesta lo mismo con un correo que existe y con uno que no', function () {
    cuentaDePrueba('existe@ejemplo.test');

    $conCuenta = $this->postJson('/v1/forgot-password', ['email' => 'existe@ejemplo.test']);
    $sinCuenta = $this->postJson('/v1/forgot-password', ['email' => 'no-existe@ejemplo.test']);

    expect($conCuenta->status())->toBe(200);
    expect($sinCuenta->status())->toBe(200);

    // La respuesta entera: un 200 con mensajes distintos seguiría contestando la pregunta.
    expect($sinCuenta->json())->toBe($conCuenta->json());
});

it('el mensaje no afirma que la cuenta exista', function () {
    $r = $this->postJson('/v1/forgot-password', ['email' => 'quien-sabe@ejemplo.test']);

    $mensaje = $r->json('message');

    expect($mensaje)->toBeString();
    expect(strtolower($mensaje))->toContain('si esa cuenta existe');
});

it('pedirlo dos veces seguidas no devuelve un error', function () {
    cuentaDePrueba('insistente@ejemplo.test');

    $primera = $this->postJson('/v1/forgot-password', ['email' => 'insistente@ejemplo.test']);
    $segunda = $this->postJson('/v1/forgot-password', ['email' => 'insistente@ejemplo.test']);

    expect($primera->status())->toBe(200);

    // RESET_THROTTLED caía antes en el 500 del correo desconocido; el 429 de la ruta es legítimo.
    expect($segunda->status())->toBeIn([200, 429]);

    if ($segunda->status() === 200) {
        expect($segunda->json())->toBe($primera->json());
    }
});

it('quien SI tiene cuenta recibe el aviso, aunque la respuesta sea generica', function () {
    // Una respuesta que no distingue también se conseguiría no enviando nunca nada.
    $u = cuentaDePrueba('recibe@ejemplo.test');

    $this->postJson('/v1/forgot-password', ['email' => 'recibe@ejemplo.test'])
        ->assertOk();

    Notification::assertSentTo($u, RestablecerContrasena::class);

    Notification::assertCount(1);
});
