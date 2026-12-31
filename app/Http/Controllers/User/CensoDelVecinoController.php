<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\GuardarCensoRequest;
use App\Services\Conjuntos\CensoDelConjunto;
use App\Services\Conjuntos\MiResidencia;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Los datos del apartamento de quien pide: dueño o arrendatario, vehículos y mascotas.
class CensoDelVecinoController extends Controller
{
    public function __construct(private readonly CensoDelConjunto $censo) {}

    public function show(Request $request): JsonResponse
    {
        $r = $this->residencia($request);

        return response()->json(['data' => $this->censo->delVecino($r), 'topes' => $this->censo->topes($r->complexId)]);
    }

    public function guardar(GuardarCensoRequest $request): JsonResponse
    {
        $r = $this->residencia($request);
        try {
            $this->censo->guarda($r, (int) $request->user()->getKey(), $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Guardado. La administración lo va a revisar.', 'data' => $this->censo->delVecino($r)]);
    }

    private function residencia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }
}
