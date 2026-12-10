<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Operacion\LandingRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

// Un Mailable y no `Mail::raw`: `MailFake::raw()` no registra nada y la prueba seria ciega.
class SolicitudDeLaWeb extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public LandingRequest $solicitud) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: sprintf(
            '[%s] %s: %s',
            config('app.name'),
            $this->solicitud->due_at ? 'Solicitud CON PLAZO' : 'Solicitud nueva',
            LandingRequest::etiquetaDeTipo((string) $this->solicitud->type),
        ));
    }

    public function content(): Content
    {
        return new Content(text: 'correos.solicitud-de-la-web', with: [
            'etiqueta' => LandingRequest::etiquetaDeTipo((string) $this->solicitud->type),
            'panel' => rtrim((string) config('app.panel_url'), '/'),
        ]);
    }
}
