<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio\Concerns;

use App\Services\Inventario\CantidadInvalida;
use App\Services\Inventario\SinExistencias;
use Closure;
use Illuminate\Http\JsonResponse;
use RuntimeException;

// Los rechazos de inventario, compras y conteo con el mismo código y la misma frase en las tres.
trait RespuestasDeInventario
{
    private const FRASES = [
        'no_existe' => [404, 'No lo encontramos en tu tienda.'],
        'cerrada' => [409, 'Esa compra ya está cerrada.'],
        'cerrado' => [409, 'Ese conteo ya está cerrado.'],
        'no_cancelable' => [409, 'Solo se cancela una compra que no ha empezado a llegar.'],
        'no_editable' => [409, 'Solo se edita una compra que no ha empezado a llegar.'],
        'no_confirmable' => [409, 'Solo se confirma una compra en borrador.'],
        'no_devolvible' => [409, 'Solo se devuelve mercancía de una compra que ya llegó.'],
    ];

    private function responder(Closure $hacer): JsonResponse
    {
        try {
            return $hacer();
        } catch (CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], $e instanceof SinExistencias ? 409 : 422);
        } catch (RuntimeException $e) {
            [$codigo, $frase] = self::FRASES[$e->getMessage()] ?? throw $e;

            return response()->json(['message' => $frase], $codigo);
        }
    }
}
