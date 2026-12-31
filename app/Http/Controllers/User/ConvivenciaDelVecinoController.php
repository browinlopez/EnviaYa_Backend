<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\MensajeDelCasoRequest;
use App\Services\Conjuntos\ConvivenciaDelConjunto;
use App\Services\Conjuntos\MiResidencia;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Los llamados al apartamento de quien pide; los lee y responde cualquiera de la casa.
class ConvivenciaDelVecinoController extends Controller
{
    public function __construct(private readonly ConvivenciaDelConjunto $convivencia) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->convivencia->delVecino($this->residencia($request))]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $llamado = $this->convivencia->unoDelVecino($this->residencia($request), $id);

        return $llamado
            ? response()->json(['data' => ConvivenciaDelConjunto::resumen($llamado) + $this->convivencia->conversacion($llamado)])
            : $this->noEsSuyo();
    }

    public function responder(MensajeDelCasoRequest $request, int $id): JsonResponse
    {
        try {
            $llamado = $this->convivencia->respondeElVecino(
                $this->residencia($request), $id, (int) $request->user()->getKey(), (string) $request->validated('body'),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $llamado ? response()->json(['message' => 'Tu respuesta le llegó a la administración.', 'status' => $llamado->status], 201) : $this->noEsSuyo();
    }

    public function apelar(MensajeDelCasoRequest $request, int $id): JsonResponse
    {
        try {
            $llamado = $this->convivencia->apela($this->residencia($request), $id, (int) $request->user()->getKey(), (string) $request->validated('body'));
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $llamado ? response()->json(['message' => 'Apelación enviada. Te avisamos cuando la resuelvan.'], 201) : $this->noEsSuyo();
    }

    private function noEsSuyo(): JsonResponse
    {
        return response()->json(['message' => 'No encontramos ese llamado.'], 404);
    }

    private function residencia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }
}
