<?php

use App\Http\Controllers\Auth\NewPasswordController;
use App\Http\Controllers\Auth\PasswordResetLinkController;
use Illuminate\Support\Facades\Route;

/*
 * AQUI NO HAY REGISTRO, Y ES A PROPOSITO.
 *
 * Breeze trae de fabrica `GET/POST /register`, y en este proyecto el
 * controlador creaba el usuario con `'rol' => 4` —administrador— y ademas le
 * iniciaba la sesion. `EnsureAdmin`, que es la puerta del panel interno,
 * comprueba exactamente una cosa: que el rol sea 4.
 *
 * O sea que habia un formulario publico, sin invitacion ni aprobacion, que
 * repartia el rol de administrador. No hacia falta explotar nada: se rellenaba.
 * Estuvo servido en produccion.
 *
 * Las cuentas de verdad se crean por dos caminos, los dos con su rol correcto:
 *
 *   · la app, por `POST /v1/register` (`RegistroController`);
 *   · el panel, dando de alta a alguien desde dentro y ya autenticado.
 *
 * Si algun dia hace falta un alta web, que NO sea esta: que no asigne rol por
 * defecto y que exija invitacion.
 */
// Sin login web: solo la página a la que lleva el enlace del correo para cambiar la contraseña.
Route::middleware('guest')->group(function () {
    Route::get('forgot-password', [PasswordResetLinkController::class, 'create'])
        ->name('password.request');

    Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
        ->name('password.email');

    Route::get('reset-password/{token}', [NewPasswordController::class, 'create'])
        ->name('password.reset');

    Route::post('reset-password', [NewPasswordController::class, 'store'])
        ->name('password.store');
});
