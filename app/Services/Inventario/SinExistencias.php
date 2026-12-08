<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use RuntimeException;

// La base rechazó apartar o descontar: no alcanza lo vendible, el lote venció o no hay saldo.
final class SinExistencias extends RuntimeException {}
