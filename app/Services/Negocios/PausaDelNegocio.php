<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Events\NegocioCambioDeEstado;
use App\Models\Business;
use Illuminate\Support\Carbon;

// «Recibiendo pedidos» lo pulsa el tendero o, si hace falta, la central: las mismas reglas.
class PausaDelNegocio
{
    public function poner(Business $negocio, bool $recibe, ?string $hasta): Business
    {
        // Encender borra la hora: si no, queda guardada una pausa vencida que habría que explicar.
        $negocio->accepting_orders = $recibe;
        // Llega en UTC: el cast la guardaría como hora de Colombia y la pausa duraría cinco horas de más.
        $negocio->accepting_until = $recibe || ! $hasta
            ? null
            : Carbon::parse($hasta)->setTimezone(config('app.timezone'));
        $negocio->accepting_changed_at = now();
        $negocio->save();

        $fresco = $negocio->fresh() ?? $negocio;
        // Si el canal en vivo falla, el interruptor ya quedó guardado: no se devuelve error por eso.
        rescue(fn () => NegocioCambioDeEstado::dispatch(
            (int) $fresco->getKey(),
            (bool) $fresco->recibiendo_ahora,
            $fresco->accepting_until?->toIso8601String(),
            (string) $fresco->accepting_changed_at?->toIso8601String(),
        ), report: true);

        return $fresco;
    }
}
