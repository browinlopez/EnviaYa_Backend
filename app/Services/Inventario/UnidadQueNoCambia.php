<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use DomainException;

// El saldo de la V3 queda atado a la unidad de la oferta (FK): con movimientos ya no se cambia.
final class UnidadQueNoCambia extends DomainException {}
