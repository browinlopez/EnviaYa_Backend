<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\ApartamentoEnLaAsambleaRequest;
use App\Http\Requests\User\DarPoderRequest;
use App\Http\Requests\User\VotoRequest;
use App\Services\Conjuntos\AsambleaDelVecino;
use App\Services\Conjuntos\MiResidencia;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// La citación, el poder, la llegada y el voto desde la app.
class AsambleasDelVecinoController extends Controller
{
    public function __construct(private readonly AsambleaDelVecino $asambleas) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->asambleas->lista($this->mia($request), $this->quien($request))]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $a = $this->asambleas->una($this->mia($request), $this->quien($request), $id);

        return $a === null ? $this->noEsta() : response()->json(['data' => $a]);
    }

    public function asistencia(ApartamentoEnLaAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->diceSiVa($this->mia($request), $this->quien($request), $id, (int) $request->validated('unit_id'), $request->boolean('va')), $request->boolean('va') ? 'Listo, te esperan.' : 'Listo, ya saben que no vas.');
    }

    public function llegar(ApartamentoEnLaAsambleaRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->llego($this->mia($request), $this->quien($request), $id, (int) $request->validated('unit_id')), 'Quedaste como presente.');
    }

    public function darPoder(DarPoderRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->daPoder($this->mia($request), $this->quien($request), $id, $request->validated()), 'Enviamos tu poder. La administración lo revisa.');
    }

    public function retirarPoder(Request $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->retiraPoder($this->mia($request), $this->quien($request), $id), 'Retiraste el poder.');
    }

    public function votar(VotoRequest $request, int $id, int $votacion): JsonResponse
    {
        return $this->hacer(fn () => $this->asambleas->vota($this->mia($request), $this->quien($request), $id, $votacion, (int) $request->validated('unit_id'), (int) $request->validated('option')), 'Tu voto quedó guardado.');
    }

    private function hacer(Closure $accion, string $mensaje): JsonResponse
    {
        try {
            $hecho = $accion();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $hecho === null ? $this->noEsta() : response()->json(['message' => $mensaje]);
    }

    private function noEsta(): JsonResponse
    {
        return response()->json(['message' => 'Esa asamblea no está en tu conjunto.'], 404);
    }

    private function mia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }

    private function quien(Request $request): int
    {
        return (int) $request->user()->getKey();
    }
}
