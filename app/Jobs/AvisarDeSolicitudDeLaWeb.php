<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\SolicitudDeLaWeb;
use App\Models\Operacion\LandingRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

// En la cola y no en la peticion: quien manda el formulario espera su radicado en pantalla.
class AvisarDeSolicitudDeLaWeb implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(private readonly int $solicitudId) {}

    public function handle(): void
    {
        $destinos = (array) config('alertas.correo');

        if ($destinos === []) {
            // Queda en el registro: el silencio no debe parecer un envio.
            Log::warning('ALERTAS_CORREO está vacío: la solicitud de la web no se avisó a nadie.', [
                'solicitud' => $this->solicitudId,
            ]);

            return;
        }

        $solicitud = LandingRequest::find($this->solicitudId);

        if (! $solicitud) {
            // Borrada entre el despacho y la cola: no hay nada que contar.
            return;
        }

        foreach ($destinos as $correo) {
            Mail::to($correo)->send(new SolicitudDeLaWeb($solicitud));
        }
    }
}
