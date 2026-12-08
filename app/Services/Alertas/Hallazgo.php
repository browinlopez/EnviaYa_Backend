<?php

declare(strict_types=1);

namespace App\Services\Alertas;

final class Hallazgo
{
    public function __construct(
        public readonly string $titulo,
        public readonly string $quePaso,
        public readonly string $queRevisar,
    ) {}
}
