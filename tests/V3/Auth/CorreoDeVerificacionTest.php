<?php

declare(strict_types=1);

use App\Mail\VerifyEmailCustomMail;
use Illuminate\Support\Facades\Config;

// El correo de verificación es lo primero que ve un vecino: con marca de Laravel parece estafa.
function correoDeVerificacion(): string
{
    return (new VerifyEmailCustomMail('https://ejemplo.test/verify?token=abc'))
        ->render();
}

test('el correo no lleva la marca de Laravel', function () {
    Config::set('app.name', 'Laravel');

    $html = correoDeVerificacion();

    expect($html)->not->toContain('laravel.com/img')
        ->and($html)->not->toContain('Laravel Logo')
        ->and($html)->not->toContain('All rights reserved');
});

test('lleva el logotipo de VeciPaYa y su pie', function () {
    Config::set('services.sitio.url', 'https://ejemplo.test');

    $html = correoDeVerificacion();

    expect($html)->toContain('https://ejemplo.test/logotipo.png')
        ->and($html)->toContain('Todos los derechos reservados');
});

test('el logotipo sale una sola vez', function () {
    Config::set('services.sitio.url', 'https://ejemplo.test');

    $veces = substr_count(correoDeVerificacion(), '/logotipo.png');

    expect($veces)->toBe(1);
});

test('el enlace de verificacion va en el correo', function () {
    $html = correoDeVerificacion();

    expect($html)->toContain('https://ejemplo.test/verify?token=abc')
        ->and($html)->toContain('Confirmar mi correo');
});

test('el correo no lleva emojis', function () {
    $html = correoDeVerificacion();

    $emojis = preg_match_all(
        '/[\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}]/u',
        $html,
    );

    expect($emojis)->toBe(0);
});

test('el correo trae el enlace tambien como texto', function () {
    $html = correoDeVerificacion();

    expect(substr_count($html, 'https://ejemplo.test/verify?token=abc'))
        ->toBeGreaterThanOrEqual(2);
});

test('saluda por el primer nombre y va en español', function () {
    $html = (new VerifyEmailCustomMail('https://ejemplo.test/verify?token=abc', 'Ana María Pérez'))->render();

    expect($html)->toContain('Ana, tu barrio ya te está esperando')
        ->and($html)->toContain('lang="es"');
});
