<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// La tienda no ha guardado ningún datáfono: no hay a dónde mandar el cobro.
class SinDatafono extends RuntimeException {}
