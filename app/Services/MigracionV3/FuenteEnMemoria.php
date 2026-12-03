<?php

declare(strict_types=1);

namespace App\Services\MigracionV3;

/** Tablas de MySQL hechas a mano: las pruebas de la migración usan solo datos inventados. */
final class FuenteEnMemoria implements Fuente
{
    /** @param array<string, list<array<string, mixed>>> $tablas */
    public function __construct(private readonly array $tablas) {}

    public function filas(string $tabla): array
    {
        return $this->tablas[$tabla] ?? [];
    }
}
