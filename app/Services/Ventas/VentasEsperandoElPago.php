<?php

declare(strict_types=1);

namespace App\Services\Ventas;

use RuntimeException;

// La base no deja cerrar un turno con ventas del mostrador abiertas (QR o datáfono esperando).
final class VentasEsperandoElPago extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Hay ventas de mostrador esperando el pago: termínalas o cancélalas antes de cerrar.');
    }
}
