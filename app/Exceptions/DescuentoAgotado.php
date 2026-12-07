<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

// Hereda de RuntimeException para que el `catch` del pedido la siga atrapando como antes.
class DescuentoAgotado extends RuntimeException
{
    // Sin `catch` propio (el mostrador) llega a la pantalla como 422 con su motivo.
    public function render(): JsonResponse
    {
        return response()->json(['message' => $this->getMessage()], 422);
    }
}
