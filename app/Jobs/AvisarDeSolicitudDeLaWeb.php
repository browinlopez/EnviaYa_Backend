<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Mail\SolicitudDeLaWeb;
use App\Models\Operacion\LandingRequest;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Avisa al equipo de que alguien escribió por la web.
 *
 * `LandingRequestController` guardaba la solicitud y no avisaba a nadie: su
 * propia cabecera lo decía. La bandeja del panel existe, pero sólo funciona si
 * alguien se acuerda de abrirla, y hay dos tipos con PLAZO PROMETIDO POR
 * ESCRITO en la web —la eliminación de cuenta y la PQRS, quince días hábiles
 * cada una— donde enterarse tarde es incumplir una promesa pública.
 *
 * FUERA DE LA PETICIÓN, y no un `Mail::raw` en el controlador. El formulario es
 * público y sin sesión: quien lo manda está esperando el radicado en pantalla.
 * Un SMTP que tarda cinco segundos —o que no responde— se los cobraría a esa
 * persona, y si el envío lanzara, la solicitud se perdería DESPUÉS de estar
 * guardada, que es la única cosa que este endpoint existe para no hacer.
 *
 * Se despacha con la fila ya escrita y sólo lleva su identificador: el aviso se
 * arma leyendo la solicitud al correrse, así que un cambio de estado entre el
 * envío y el correo no manda un dato viejo.
 *
 * NO REINTENTA MÁS DE TRES VECES ni se queda en la cola para siempre. Un buzón
 * mal escrito en `ALERTAS_CORREO` haría que cada solicitud reintentara sin fin;
 * la solicitud ya está guardada y visible en el panel, así que el aviso es una
 * ayuda y no la fuente de verdad.
 */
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
            /*
             * Sin buzón no hay a quién avisar, y no es un fallo del trabajo:
             * `configuracion:comprobar` ya nombra ALERTAS_CORREO como una de
             * las variables que fallan en silencio. Queda en el registro para
             * que no parezca que el aviso salió.
             */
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
