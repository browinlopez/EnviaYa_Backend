<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

// La base de hoy (MySQL) vista como tablas en memoria: es pequeña y así las pruebas usan arreglos.
interface Fuente
{
    /** @return list<array<string, mixed>> */
    public function filas(string $tabla): array;
}
