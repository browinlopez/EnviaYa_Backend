<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// Hereda de RuntimeException para que el `catch` del pedido la siga atrapando como antes.
class DescuentoAgotado extends RuntimeException {}
