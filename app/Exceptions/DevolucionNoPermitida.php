<?php

declare(strict_types=1);

namespace App\Exceptions;

use DomainException;

// Lo que la tienda pidió no se puede devolver o cambiar; el mensaje va tal cual al panel.
class DevolucionNoPermitida extends DomainException {}
