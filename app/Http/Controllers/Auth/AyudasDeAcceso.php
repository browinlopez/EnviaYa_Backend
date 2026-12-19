<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Mail\VerifyEmailCustomMail;
use App\Models\User;
use App\Services\Identidad\EnlaceDeVerificacion;
use Illuminate\Support\Facades\Mail;

/**
 * Auxiliares que usan varios controladores del panel.
 *
 * Estaban sueltos dentro del controlador gordo. Aca no se duplican:
 * quien los necesite usa el trait.
 */
trait AyudasDeAcceso
{
    private function sendVerificationEmail(User $user)
    {
        $actionUrl = config('app.url') // 👈 BACKEND
            .'/verify-email?token='
            .app(EnlaceDeVerificacion::class)->emitir($user);

        Mail::to($user->email)->send(
            new VerifyEmailCustomMail($actionUrl, (string) $user->name)
        );
    }
}
