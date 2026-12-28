<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Business;
use App\Services\Negocios\HorarioDelNegocio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;

// Un solo rechazo para pedir, cotizar y mandar la preorden: la app vieja deja tocar «+» cerrada.
final class TiendaCerrada
{
    public const MOTIVO = 'negocio_cerrado';

    private const DIAS = ['domingo', 'lunes', 'martes', 'miércoles', 'jueves', 'viernes', 'sábado'];

    // Nula si recibe pedidos; si no, el 422 con `reason` y `abre_de_nuevo` que la app ya sabe leer.
    public static function rechazo(Business $negocio, ?CarbonInterface $ahora = null): ?JsonResponse
    {
        if ($negocio->recibiendo_ahora) {
            return null;
        }

        $abre = app(HorarioDelNegocio::class)->proximaApertura($negocio, $ahora);

        return response()->json([
            'message' => self::mensaje($negocio, $abre, $ahora),
            'reason' => self::MOTIVO,
            'abre_de_nuevo' => $abre?->toIso8601String(),
        ], 422);
    }

    public static function mensaje(Business $negocio, ?CarbonImmutable $abre, ?CarbonInterface $ahora = null): string
    {
        $base = $negocio->interruptor_encendido
            ? 'La tienda está cerrada por ahora.'
            : 'La tienda está en pausa y no recibe pedidos por ahora.';

        if ($abre === null) {
            return "{$base} Puedes pedir cuando abra o escoger otra.";
        }

        // «a. m.» ya trae el punto final de la frase.
        return "{$base} Abre ".self::cuando($negocio, $abre, $ahora);
    }

    // «hoy a las 7:00 a. m.», como lo dice la app: por días del calendario y en la zona de la tienda.
    private static function cuando(Business $negocio, CarbonImmutable $abre, ?CarbonInterface $ahora): string
    {
        $zona = $negocio->timezone ?: (string) config('app.timezone');
        $local = $abre->setTimezone($zona);
        $hoy = CarbonImmutable::instance($ahora ?? CarbonImmutable::now())->setTimezone($zona)->startOfDay();
        $dias = (int) $hoy->diffInDays($local->startOfDay());

        $dia = match (true) {
            $dias <= 0 => 'hoy',
            $dias === 1 => 'mañana',
            default => 'el '.self::DIAS[$local->dayOfWeek],
        };

        $sufijo = $local->hour < 12 ? 'a. m.' : 'p. m.';
        $hora = ($local->hour % 12 ?: 12).':'.$local->format('i');

        return "{$dia} a las {$hora} {$sufijo}";
    }
}
