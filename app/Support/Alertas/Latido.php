<?php

declare(strict_types=1);

namespace App\Support\Alertas;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

// En la caché compartida (la base): el planificador lo escribe y el monitor lo lee en otro proceso.
class Latido
{
    public static function marcar(string $clave): void
    {
        Cache::forever(self::llave($clave, 'ok'), now()->getTimestamp());
    }

    public static function fallo(string $clave, string $motivo): void
    {
        Cache::forever(self::llave($clave, 'fallo'), ['cuando' => now()->getTimestamp(), 'motivo' => $motivo]);
    }

    public static function ultimo(string $clave): ?Carbon
    {
        $ts = Cache::get(self::llave($clave, 'ok'));

        // Redis lo devuelve como texto: con `is_int` nunca se leía y cada tarea salía «detenida» a diario.
        return is_numeric($ts) ? Carbon::createFromTimestamp((int) $ts) : null;
    }

    /** @return array{cuando: Carbon, motivo: string}|null */
    public static function ultimoFallo(string $clave): ?array
    {
        $f = Cache::get(self::llave($clave, 'fallo'));

        if (! is_array($f) || ! isset($f['cuando'])) {
            return null;
        }

        return ['cuando' => Carbon::createFromTimestamp((int) $f['cuando']), 'motivo' => (string) $f['motivo']];
    }

    // Sin registro (caché vaciada o tarea nueva) se cuenta desde ahora, para no avisar en falso.
    public static function desde(string $clave): Carbon
    {
        $ultimo = self::ultimo($clave);

        if ($ultimo !== null) {
            return $ultimo;
        }

        Cache::add(self::llave($clave, 'base'), now()->getTimestamp());

        return Carbon::createFromTimestamp((int) Cache::get(self::llave($clave, 'base'), now()->getTimestamp()));
    }

    private static function llave(string $clave, string $que): string
    {
        return "latido:{$clave}:{$que}";
    }
}
