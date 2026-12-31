<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\EscribirALaAdministracionRequest;
use App\Http\Requests\User\MensajeDelCasoRequest;
use App\Models\Conjunto\ComplexCase;
use App\Services\Conjuntos\CasosDelConjunto;
use App\Services\Conjuntos\MiResidencia;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Las PQRS del vecino con su administración; solo ve las que escribió con su cuenta.
class CasosDelVecinoController extends Controller
{
    public function __construct(private readonly CasosDelConjunto $casos) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->casos->delVecino($this->residencia($request)->complexId, (int) $request->user()->getKey())]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $caso = ComplexCase::where('complex_id', $this->residencia($request)->complexId)
            ->where('user_id', $request->user()->getKey())->whereKey($id)->first();

        return $caso
            ? response()->json(['data' => CasosDelConjunto::resumen($caso) + $this->casos->conversacion($caso)])
            : $this->noEsSuyo();
    }

    public function store(EscribirALaAdministracionRequest $request): JsonResponse
    {
        try {
            $caso = $this->casos->abrir(
                $this->residencia($request), (int) $request->user()->getKey(), $request->validated(), array_values($request->file('photos') ?? []),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Le llegó a la administración. Te avisamos cuando responda.', 'id' => $caso->id, 'code' => $caso->code,
        ], 201);
    }

    public function responder(MensajeDelCasoRequest $request, int $id): JsonResponse
    {
        try {
            $caso = $this->casos->escribeElVecino(
                $this->residencia($request)->complexId, $id, (int) $request->user()->getKey(), (string) $request->validated('body'),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $caso ? response()->json(['message' => 'Enviado.', 'status' => $caso->status], 201) : $this->noEsSuyo();
    }

    private function noEsSuyo(): JsonResponse
    {
        return response()->json(['message' => 'No encontramos ese caso.'], 404);
    }

    private function residencia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }
}
