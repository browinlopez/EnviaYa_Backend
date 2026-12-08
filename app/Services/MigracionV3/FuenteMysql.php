<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lee la copia de MySQL por la conexión `mysql_origen`; cada tabla se lee una vez. */
final class FuenteMysql implements Fuente
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $leidas = [];

    public function __construct(private readonly string $conexion = 'mysql_origen') {}

    public function filas(string $tabla): array
    {
        if (isset($this->leidas[$tabla])) {
            return $this->leidas[$tabla];
        }

        // Una tabla que aún no existe en una copia vieja cuenta como vacía, no como error.
        if (! Schema::connection($this->conexion)->hasTable($tabla)) {
            return $this->leidas[$tabla] = [];
        }

        $filas = DB::connection($this->conexion)->table($tabla)->get()
            ->map(fn (object $f): array => (array) $f)->values()->all();

        return $this->leidas[$tabla] = $filas;
    }
}
