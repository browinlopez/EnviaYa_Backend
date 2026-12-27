<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\CasoDeSoporte;
use App\Models\Operacion\Pqrs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

// Hermano de AvisarDeSolicitudDeLaWeb: un caso de la app o de Aliados también le llega al equipo.
class AvisarDeCasoDeSoporte implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(private readonly int $pqrsId) {}

    public function handle(): void
    {
        $destinos = (array) config('alertas.correo');

        if ($destinos === []) {
            Log::warning('ALERTAS_CORREO está vacío: el caso de soporte no se avisó a nadie.', ['pqrs' => $this->pqrsId]);

            return;
        }

        $caso = Pqrs::find($this->pqrsId);

        if (! $caso) {
            return;
        }

        foreach ($destinos as $correo) {
            Mail::to($correo)->send(new CasoDeSoporte($caso));
        }
    }
}
