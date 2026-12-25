<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// El domiciliario lleva varios datáfonos y nadie dijo con cuál cobrar.
class DatafonoPorEscoger extends RuntimeException {}
