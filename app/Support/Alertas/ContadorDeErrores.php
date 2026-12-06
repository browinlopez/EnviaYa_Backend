<?php

declare(strict_types=1);

namespace App\Support\Alertas;

use Illuminate\Support\Facades\Cache;
use Throwable;

// Un contador por minuto en la caché compartida: los escribe la API y los suma el planificador.
class ContadorDeErrores
{
    public static function anotar(): void
    {
        $llave = self::llave((int) floor(now()->getTimestamp() / 60));

        try {
            Cache::add($llave, 0, now()->addHours(2));
            Cache::increment($llave);
        } catch (Throwable) {
            // Si la caché es la que falla, contar no puede tumbar además la respuesta.
        }
    }

    public static function enLosUltimos(int $minutos): int
    {
        $ahora = (int) floor(now()->getTimestamp() / 60);
        $total = 0;

        for ($m = $ahora - $minutos + 1; $m <= $ahora; $m++) {
            $total += (int) Cache::get(self::llave($m), 0);
        }

        return $total;
    }

    private static function llave(int $minuto): string
    {
        return "alertas:errores:{$minuto}";
    }
}
