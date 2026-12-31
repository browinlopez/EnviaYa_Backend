<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AvisoProgramadoRequest;
use App\Models\Conjunto\ComplexScheduledNotice;
use App\Services\Conjuntos\AvisosProgramados;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Comunicados que salen solos. Son de la cartelera, así que van detrás de su módulo.
class AvisosProgramadosController extends Controller
{
    public function __construct(private readonly AvisosProgramados $avisos) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->avisos->lista($this->conjunto($request))->map(AvisosProgramados::paraElPanel(...))->values()]);
    }

    public function programar(AvisoProgramadoRequest $request): JsonResponse
    {
        return $this->responde(fn () => $this->avisos->programar($this->conjunto($request), (int) $request->user()->getKey(), $request->validated()), 'Aviso programado.', 201);
    }

    public function cambiar(AvisoProgramadoRequest $request, int $id): JsonResponse
    {
        return $this->responde(fn () => $this->avisos->cambiar($this->conjunto($request), $id, $request->validated()), 'Aviso actualizado.');
    }

    public function pausar(Request $request, int $id): JsonResponse
    {
        return $this->responde(fn () => $this->avisos->pausar($this->conjunto($request), $id), 'Aviso en pausa.');
    }

    public function reanudar(Request $request, int $id): JsonResponse
    {
        return $this->responde(fn () => $this->avisos->reanudar($this->conjunto($request), $id), 'Aviso activo otra vez.');
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        return $this->responde(fn () => $this->avisos->cancelar($this->conjunto($request), $id), 'Aviso cancelado.');
    }

    /** @param callable(): ?ComplexScheduledNotice $hacer */
    private function responde(callable $hacer, string $mensaje, int $codigo = 200): JsonResponse
    {
        try {
            $aviso = $hacer();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $aviso === null
            ? response()->json(['message' => 'Ese aviso no es de tu conjunto.'], 404)
            : response()->json(['message' => $mensaje, 'data' => AvisosProgramados::paraElPanel($aviso)], $codigo);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
