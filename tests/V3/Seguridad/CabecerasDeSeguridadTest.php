<?php

declare(strict_types=1);

// Las cabeceras van en toda respuesta, también en los errores; HSTS solo en producción.
it('la API responde con nosniff, sin marcos y con política de referencia', function () {
    $this->getJson('/v1/ruta-que-no-existe')->assertNotFound()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeaderMissing('Strict-Transport-Security');
});

it('en producción agrega HSTS', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->getJson('/v1/ruta-que-no-existe')->assertHeader('Strict-Transport-Security', 'max-age=15552000');
});
