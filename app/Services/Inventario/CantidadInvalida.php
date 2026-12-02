<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use InvalidArgumentException;

// Un saldo negativo o con decimales en lo que se vende por unidad: la V3 lo rechazaría igual.
final class CantidadInvalida extends InvalidArgumentException {}
