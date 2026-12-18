<?php

declare(strict_types=1);

namespace App\Mail;

use App\Services\Reportes\InformeDelPanel;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

// El informe que se manda desde Reportes: el archivo adjunto y las conclusiones en el cuerpo.
class InformeDelPanelMail extends Mailable
{
    public function __construct(
        public array $datos,
        public string $archivo,
        public string $nombreArchivo,
        public string $tipo,
        public string $remitente,
        public ?string $nota = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "VeciPa'Ya · ".$this->datos['titulo'].' · '.InformeDelPanel::alcance($this->datos));
    }

    public function content(): Content
    {
        return new Content(view: 'correos.informe-del-panel', with: [
            'd' => $this->datos,
            'alcance' => InformeDelPanel::alcance($this->datos),
        ]);
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->archivo, $this->nombreArchivo)->withMime($this->tipo)];
    }
}
