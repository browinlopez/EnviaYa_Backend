<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

// El Mostrador no fía: sin cupo, pasa del cupo o la tienda no puede fiar. El mensaje va tal cual.
class NoSeFia extends RuntimeException {}
