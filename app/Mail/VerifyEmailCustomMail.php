<?php

declare(strict_types=1);

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Queue\SerializesModels;

class VerifyEmailCustomMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $actionUrl,
        // Solo el primer nombre, para el saludo: «¡Hola, Ana!».
        public string $nombre = '',
    ) {}

    public function build()
    {
        return $this
            ->subject('Confirma tu correo y entra a VeciPa’Ya')
            ->markdown('emails.verify-email', [
                'actionUrl' => $this->actionUrl,
                'nombre' => $this->nombre,
            ]);
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            markdown: 'emails.verify-email',
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
