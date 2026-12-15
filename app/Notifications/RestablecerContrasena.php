<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Notifications\Messages\MailMessage;

// La de Laravel salía en inglés y con la plantilla de bienvenida, que es la genérica del proyecto.
class RestablecerContrasena extends ResetPassword
{
    /** @param  mixed  $notifiable */
    public function toMail($notifiable): MailMessage
    {
        $minutos = (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);

        return (new MailMessage)
            ->subject('Restablece tu contraseña de VeciPa’Ya')
            ->markdown('emails.restablecer-contrasena', [
                'url' => $this->resetUrl($notifiable),
                'minutos' => $minutos,
            ]);
    }
}
