<?php

declare(strict_types=1);

namespace App\Support;

// Expresiones de fecha de PostgreSQL en un solo lugar, para no escribirlas a mano en cada consulta.
class SqlPortable
{
    /** "2026-08" a partir de una columna de fecha. */
    public static function anioMes(string $columna): string
    {
        return "to_char({$columna}, 'YYYY-MM')";
    }

    /** La hora del día (0-23) de una columna de fecha, en la zona de la sesión. */
    public static function hora(string $columna): string
    {
        return "CAST(EXTRACT(HOUR FROM {$columna}) AS INTEGER)";
    }

    /** Sólo la fecha, sin la hora. */
    public static function soloFecha(string $columna): string
    {
        return "DATE({$columna})";
    }

    /** Minutos entre dos instantes. */
    public static function minutosEntre(string $desde, string $hasta): string
    {
        return "(EXTRACT(EPOCH FROM ({$hasta} - {$desde})) / 60)";
    }
}
