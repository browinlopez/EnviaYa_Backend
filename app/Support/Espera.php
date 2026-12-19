<?php

declare(strict_types=1);

namespace App\Support;

// El tiempo que falta para volver a intentar, dicho como lo diría una persona.
final class Espera
{
    public static function texto(int $segundos): string
    {
        if ($segundos < 60) {
            return $segundos === 1 ? '1 segundo' : "{$segundos} segundos";
        }

        $minutos = (int) ceil($segundos / 60);

        return $minutos === 1 ? '1 minuto' : "{$minutos} minutos";
    }
}
