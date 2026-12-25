<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Area;
use App\Models\Operacion\LandingRequest;
use Illuminate\Database\Eloquent\Builder;

// Cada solicitud de la web la atiende el área que responde por ella, no toda la que ve la bandeja.
final class SolicitudesPorArea
{
    /** Código del área => tipos que le tocan; el área que no aparece ve todos. */
    public const TIPOS = [
        'calidad' => ['eliminacion', 'pqrs', 'otro'],
        'sst' => ['domiciliario'],
        'comercial' => ['comercio', 'conjunto', 'vecino', 'cobertura', 'otro'],
        'asesores_comerciales' => ['comercio', 'conjunto', 'vecino', 'cobertura'],
    ];

    /** @return list<string>|null null cuando el área ve todos los tipos */
    public static function tiposDe(?Area $area): ?array
    {
        if ($area === null || $area->is_system) {
            return null;
        }

        return self::TIPOS[$area->code] ?? null;
    }

    /**
     * @param  Builder<LandingRequest>  $consulta
     * @return Builder<LandingRequest>
     */
    public static function filtrar(Builder $consulta, ?Area $area): Builder
    {
        $tipos = self::tiposDe($area);

        return $tipos === null
            ? $consulta
            : $consulta->whereIn('landing_requests.type', array_map([LandingRequest::class, 'enIngles'], $tipos));
    }

    public static function leToca(?Area $area, LandingRequest $solicitud): bool
    {
        $tipos = self::tiposDe($area);

        return $tipos === null || in_array($solicitud->type, $tipos, true);
    }
}
