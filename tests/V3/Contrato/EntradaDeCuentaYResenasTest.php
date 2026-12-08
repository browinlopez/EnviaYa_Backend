<?php

use Laravel\Sanctum\Sanctum;
use Tests\V3\Identidad\Personas;
use Tests\V3\Negocios\Tiendas;

// Rutas públicas: solo las protegen el limitador y el token, así que lo que aceptan queda fijado.
test('pedir el codigo de recuperacion exige un correo con forma de correo', function () {
    $this->postJson('/v1/forgot-password', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);

    $this->postJson('/v1/forgot-password', ['email' => 'esto-no-es-un-correo'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('confirmar la contrasena exige token, correo y una clave confirmada', function () {
    $this->postJson('/v1/reset-password', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['token', 'email', 'password']);
});

// `confirmed` evita que un error de dedo deje a alguien fuera justo cuando viene de recuperarla.
test('una contrasena nueva sin confirmar no pasa', function () {
    $this->postJson('/v1/reset-password', [
        'token' => '123456',
        'email' => 'alguien@ejemplo.com',
        'password' => 'claveNueva123',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);
});

test('una contrasena de menos de seis caracteres no pasa', function () {
    $this->postJson('/v1/reset-password', [
        'token' => '123456',
        'email' => 'alguien@ejemplo.com',
        'password' => 'corta',
        'password_confirmation' => 'corta',
    ])->assertStatus(422)->assertJsonValidationErrors(['password']);
});

test('reenviar la verificacion exige un correo', function () {
    $this->postJson('/v1/resend-verification-email', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['email']);
});

test('verificar el correo exige el token', function () {
    $this->getJson('/verify-email')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['token']);
});

test('las resenas de un negocio exigen un negocio que exista', function () {
    $this->postJson('/v1/reviews/business/by', ['business_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['business_id']);
});

test('las resenas de un domiciliario exigen uno que exista', function () {
    Sanctum::actingAs(Personas::con(1));

    $this->postJson('/v1/reviews/domiciliary/by', ['domiciliary_id' => 999999])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['domiciliary_id']);
});

// La contraparte: con solo el rechazo, una regla que rechazara TODO pasaría igual.
test('un negocio que si existe no da error de validacion', function () {
    $negocio = Tiendas::crear();

    $this->postJson('/v1/reviews/business/by', ['business_id' => $negocio->id])
        ->assertJsonMissingPath('errors.business_id');
});
