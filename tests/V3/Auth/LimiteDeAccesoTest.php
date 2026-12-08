<?php

declare(strict_types=1);

// Sin límite, el login deja probar claves sin freno.
it('sin configurar nada, el límite de acceso sigue en 10 por minuto', function () {
    expect(config('auth.intentos_de_acceso'))->toBe(10);

    $intento = fn () => $this->postJson('/v1/login', [
        'email' => 'nadie@example.com',
        'password' => 'no-es-esta',
    ]);

    for ($i = 0; $i < 10; $i++) {
        expect($intento()->status())->not->toBe(429);
    }

    $intento()->assertStatus(429);
});
