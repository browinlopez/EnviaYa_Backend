<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class VerifyEmailCustomMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $actionUrl,
        // Solo el primer nombre va en el titular: «Ana, tu barrio ya te está esperando».
        public string $nombre = '',
    ) {}

    public function build()
    {
        return $this
            ->subject('Confirma tu correo y entra a VeciPa’Ya')
            ->view('emails.verify-email', [
                'actionUrl' => $this->actionUrl,
                'nombre' => $this->nombre,
            ]);
    }
}
