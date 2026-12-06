<?php

declare(strict_types=1);

namespace App\Services\Respaldos;

use Illuminate\Database\Connection;
use Throwable;

// Lo mínimo para fiarse de una copia restaurada: tablas, dinero completo y líneas sin pedido.
class RevisionDeLaCopia
{
    /** @return list<array{0: bool, 1: string}> */
    public function revisar(Connection $restaurada, Connection $viva, string $driver): array
    {
        $salida = [];
        $enLaCopia = $this->tablas($restaurada, $driver);
        $salida[] = [$enLaCopia > 0, "Tablas: {$enLaCopia} en la copia, {$this->tablas($viva, $driver)} en la base viva."];

        foreach ((array) config('respaldos.prueba.tablas') as $tabla) {
            try {
                $n = $restaurada->table($tabla)->count();
            } catch (Throwable) {
                $salida[] = [false, "Falta la tabla {$tabla}."];

                continue;
            }

            if (! in_array($tabla, (array) config('respaldos.prueba.dinero'), true)) {
                $salida[] = [true, "{$tabla}: {$n} filas."];

                continue;
            }

            $vivas = $viva->table($tabla)->count();
            $salida[] = $n <= $vivas && ($vivas === 0 || $n > 0)
                ? [true, "{$tabla}: {$n} filas (la base viva tiene {$vivas})."]
                : [false, "{$tabla}: {$n} filas en la copia y {$vivas} en la viva; el dinero nunca se borra."];
        }

        foreach ((array) config('respaldos.prueba.huerfanos') as [$hija, $columna, $madre, $llave]) {
            $huerfanas = $restaurada->table($hija)
                ->leftJoin($madre, "{$madre}.{$llave}", '=', "{$hija}.{$columna}")
                ->whereNotNull("{$hija}.{$columna}")
                ->whereNull("{$madre}.{$llave}")
                ->count();

            $salida[] = $huerfanas === 0
                ? [true, "{$hija} sin filas huérfanas de {$madre}."]
                : [false, "{$hija} tiene {$huerfanas} filas que apuntan a un {$madre} que no está en la copia."];
        }

        return $salida;
    }

    private function tablas(Connection $c, string $driver): int
    {
        return (int) $c->scalar(match ($driver) {
            'pgsql' => "select count(*) from pg_tables where schemaname in ('app', 'audit')",
            'sqlite' => "select count(*) from sqlite_master where type = 'table'",
            default => 'select count(*) from information_schema.tables where table_schema = database()',
        });
    }
}
