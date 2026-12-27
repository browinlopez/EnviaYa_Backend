<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Operacion\Pqrs;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class CasoDeSoporte extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Pqrs $caso) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf(
            '[%s] %s %s (prioridad %s): %s',
            config('app.name'),
            ucfirst((string) $this->caso->type),
            $this->caso->code,
            (string) $this->caso->priority,
            $this->caso->subject,
        ));
    }

    public function content(): Content
    {
        return new Content(text: 'correos.caso-de-soporte', with: [
            'panel' => rtrim((string) config('app.panel_url'), '/'),
        ]);
    }
}
