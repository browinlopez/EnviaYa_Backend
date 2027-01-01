<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\EditarComunicadoRequest;
use App\Http\Requests\Conjunto\PublicarComunicadoRequest;
use App\Services\Conjuntos\CarteleraDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

// La cartelera es del administrador: el celador no publica a nombre del edificio.
class CarteleraController extends Controller
{
    public function __construct(private readonly CarteleraDelConjunto $cartelera) {}

    public function index(Request $request): JsonResponse
    {
        $filas = $this->cartelera->lista((int) $request->attributes->get('complex_id'));

        return response()->json(['data' => $filas->map(fn ($c) => CarteleraDelConjunto::paraElPanel($c))->values()]);
    }

    public function publicar(PublicarComunicadoRequest $request): JsonResponse
    {
        try {
            $comunicado = $this->cartelera->publicar(
                (int) $request->attributes->get('complex_id'), (int) $request->user()->user_id, $request->validated(),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 429);
        }

        $n = $comunicado->recipients_count;

        return response()->json([
            'message' => $n > 0 ? "Publicado: le llega a {$n} ".($n === 1 ? 'vecino' : 'vecinos').'.'
                : 'Publicado. Aún no hay vecinos confirmados que lo reciban.',
            'data' => CarteleraDelConjunto::paraElPanel($comunicado),
        ], 201);
    }

    public function editar(EditarComunicadoRequest $request, int $id): JsonResponse
    {
        try {
            $comunicado = $this->cartelera->editar(
                (int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id, $request->validated(),
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $comunicado
            ? response()->json([
                'message' => 'Comunicado corregido. Lo que ya llegó al teléfono no cambia; en la app ya se ve el nuevo.',
                'data' => CarteleraDelConjunto::paraElPanel($comunicado),
            ])
            : response()->json(['message' => 'Ese comunicado no es de tu conjunto.'], 404);
    }

    public function retirar(Request $request, int $id): JsonResponse
    {
        $comunicado = $this->cartelera->retirar((int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id);

        return $comunicado
            ? response()->json(['message' => 'Retirado de la cartelera.', 'data' => CarteleraDelConjunto::paraElPanel($comunicado)])
            : response()->json(['message' => 'Ese comunicado no es de tu conjunto.'], 404);
    }
}
