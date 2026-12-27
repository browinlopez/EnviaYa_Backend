<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio\Concerns;

use App\Services\Inventario\CantidadInvalida;
use App\Services\Inventario\ConteoVencido;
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
        'no_es_tuya' => [403, 'Las dos tiendas deben ser tuyas para trasladar mercancía.'],
        'solo_destino' => [409, 'El traslado se recibe desde la tienda a la que llega.'],
        'traslado_cerrado' => [409, 'Ese traslado ya no está en camino.'],
    ];

    private function responder(Closure $hacer): JsonResponse
    {
        try {
            return $hacer();
        } catch (ConteoVencido $e) {
            return response()->json(['message' => $e->getMessage(), 'code' => 'conteo_vencido'], 422);
        } catch (CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], $e instanceof SinExistencias ? 409 : 422);
        } catch (RuntimeException $e) {
            [$codigo, $frase] = self::FRASES[$e->getMessage()] ?? throw $e;

            return response()->json(['message' => $frase], $codigo);
        }
    }
}
