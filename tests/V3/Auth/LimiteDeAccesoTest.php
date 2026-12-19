<?php

declare(strict_types=1);

// Sin límite se prueban claves sin freno; con uno solo por IP, un conjunto con un wifi se traba.
it('por red y correo el límite de acceso es 20 por minuto', function () {
    expect(config('auth.intentos_de_acceso'))->toBe(20);

    // Correo sin cuenta: no suma fallos por cuenta, solo cuenta el límite de la ruta.
    for ($i = 0; $i < 20; $i++) {
        $r = $this->postJson('/v1/register', ['email' => 'mismo@example.com']);
        expect($r->status())->not->toBe(429);
    }

    $this->postJson('/v1/register', ['email' => 'mismo@example.com'])->assertStatus(429);
    $this->postJson('/v1/register', ['email' => 'vecino@example.com'])->assertStatus(422);
});

it('muchos vecinos por el mismo wifi entran sin trabarse, hasta el tope de la red', function () {
    expect(config('auth.intentos_por_red'))->toBe(60);

    for ($i = 0; $i < 60; $i++) {
        $r = $this->postJson('/v1/login', ['email' => "vecino{$i}@example.com", 'password' => 'no-es-esta']);
        expect($r->status())->not->toBe(429);
    }

    $this->postJson('/v1/login', ['email' => 'uno-mas@example.com', 'password' => 'no'])->assertStatus(429);
});

it('cinco claves erradas en la misma cuenta piden esperar y dicen cuánto', function () {
    $intento = fn () => $this->postJson('/v1/login', ['email' => 'Nadie@Example.com ', 'password' => 'no-es-esta']);

    $primera = $intento()->assertStatus(401);
    expect($primera->json('intentos_restantes'))->toBe(4);

    for ($i = 0; $i < 4; $i++) {
        $intento()->assertStatus(401);
    }

    $bloqueo = $this->postJson('/v1/login', ['email' => 'nadie@example.com', 'password' => 'no-es-esta'])->assertStatus(429);
    $espera = (int) $bloqueo->json('retry_after');

    expect($espera)->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and($bloqueo->headers->get('Retry-After'))->toBe((string) $espera)
        ->and($bloqueo->json('message'))->toContain('Vuelve a intentarlo en');
});

it('el 429 de la ruta también dice cuánto esperar', function () {
    for ($i = 0; $i < 20; $i++) {
        $this->postJson('/v1/register', ['email' => 'repetido@example.com']);
    }

    $r = $this->postJson('/v1/register', ['email' => 'repetido@example.com'])->assertStatus(429);

    expect((int) $r->json('retry_after'))->toBeGreaterThan(0)
        ->and($r->json('message'))->toMatch('/Vuelve a intentarlo en \d+ (segundos?|minutos?)\./');
});
