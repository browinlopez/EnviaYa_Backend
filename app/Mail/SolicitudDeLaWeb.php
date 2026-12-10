<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Operacion\LandingRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * El aviso al equipo de que alguien escribió por la web.
 *
 * UN MAILABLE Y NO `Mail::raw`. No es gusto: `MailFake::raw()` tiene el cuerpo
 * VACÍO —no registra nada—, así que con `Mail::fake()` un `Mail::raw` no se
 * puede comprobar y `assertNothingSent()` pasa aunque el correo haya salido.
 * Una prueba que no puede fallar no protege nada, y este aviso es justo el que
 * nadie va a mirar hasta el día que no llegue.
 *
 * EN TEXTO PLANO: va al buzón del equipo para decidir si llamar a alguien, no
 * a un cliente. Una plantilla con estilos sería trabajo de mantener para algo
 * que se lee en diez segundos desde el teléfono.
 *
 * El ASUNTO dice adelante si la solicitud tiene PLAZO, porque es lo único que
 * se ve en la bandeja y es lo que cambia si se atiende hoy o el viernes.
 */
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
