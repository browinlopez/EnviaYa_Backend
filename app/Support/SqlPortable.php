<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * EXPRESIONES SQL QUE FUNCIONAN EN LOS DOS MOTORES
 *
 * La aplicación corre sobre MySQL y las pruebas sobre SQLite en memoria. Casi
 * todo el código usa el constructor de consultas y eso da igual, pero las
 * funciones de fecha no se llaman igual en los dos motores: una consulta con
 * `DATE_FORMAT` funciona en producción y revienta en las pruebas.
 *
 * El efecto es peor de lo que parece: no es que la prueba falle, es que ESA
 * parte del código se queda sin prueba posible y nadie se da cuenta. Fue lo que
 * pasó con los libros de Excel de los reportes, que estuvieron sin una sola
 * prueba mientras usaban `DATE_FORMAT`.
 */
class SqlPortable
{
    /** "2026-08" a partir de una columna de fecha. */
    public static function anioMes(string $columna): string
    {
        return match (true) {
            self::esMysql() => "DATE_FORMAT({$columna},'%Y-%m')",
            self::esPostgres() => "to_char({$columna}, 'YYYY-MM')",
            default => "strftime('%Y-%m', {$columna})",
        };
    }

    /** La hora del día (0-23) de una columna de fecha. */
    public static function hora(string $columna): string
    {
        // SQLite devuelve el texto '08', no el número 8: se convierte para que
        // el agrupado y la clave del resultado sean iguales en los dos
        // motores. Sin el CAST, el panel busca la hora 8 y encuentra '08'.
        return match (true) {
            self::esMysql() => "HOUR({$columna})",
            self::esPostgres() => "CAST(EXTRACT(HOUR FROM {$columna}) AS INTEGER)",
            default => "CAST(strftime('%H', {$columna}) AS INTEGER)",
        };
    }

    /** Sólo la fecha, sin la hora. */
    public static function soloFecha(string $columna): string
    {
        // `DATE()` existe en los dos, pero se expone acá igual: tenerlo junto a
        // las demás evita que la próxima consulta lo escriba a mano y falle el
        // día que cambie algo.
        return "DATE({$columna})";
    }

    /** Minutos entre dos instantes. */
    public static function minutosEntre(string $desde, string $hasta): string
    {
        return match (true) {
            self::esMysql() => "TIMESTAMPDIFF(MINUTE, {$desde}, {$hasta})",
            self::esPostgres() => "(EXTRACT(EPOCH FROM ({$hasta} - {$desde})) / 60)",
            default => "(julianday({$hasta}) - julianday({$desde})) * 1440",
        };
    }

    // La V3: la hora sale en la zona de la sesión, que es la de la app.
    private static function esPostgres(): bool
    {
        return DB::connection()->getDriverName() === 'pgsql';
    }

    private static function esMysql(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
}
