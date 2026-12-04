<?php

declare(strict_types=1);

it('la raíz redirige al sitio público', function () {
    expect(config('services.sitio.url'))->toStartWith('http');

    $this->get('/')->assertStatus(302)->assertRedirect(config('services.sitio.url'));
});

it('el destino sale de la configuración, no escrito a mano', function () {
    // Cambiar de dominio no debería exigir tocar código.
    config(['services.sitio.url' => 'https://otro-sitio.example']);

    $this->get('/')->assertRedirect('https://otro-sitio.example');
});
