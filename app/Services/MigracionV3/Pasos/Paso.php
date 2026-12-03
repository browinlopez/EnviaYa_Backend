<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;

// Cada paso corre entero en una transacción: o queda hecho y anotado, o no deja nada.
interface Paso
{
    public function nombre(): string;

    /** @return int filas escritas */
    public function ejecutar(Contexto $c): int;
}
