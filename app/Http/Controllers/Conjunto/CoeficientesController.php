<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Exports\Conjunto\PlantillaDeCoeficientes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\ApartamentosDeLaAsambleaRequest;
use App\Http\Requests\Conjunto\CoeficienteRequest;
use App\Http\Requests\Conjunto\SubirCoeficientesRequest;
use App\Services\Conjuntos\CoeficientesDelConjunto;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// Cuánto pesa cada apartamento: uno por uno, o con un Excel.
class CoeficientesController extends Controller
{
    public function __construct(private readonly CoeficientesDelConjunto $coeficientes) {}

    public function index(ApartamentosDeLaAsambleaRequest $request): JsonResponse
    {
        return response()->json($this->coeficientes->lista($this->conjunto($request), $request->validated()));
    }

    public function poner(CoeficienteRequest $request): JsonResponse
    {
        try {
            $this->coeficientes->poner($this->conjunto($request), (int) $request->user()->getKey(), $request->validated());
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return response()->json(['message' => 'Coeficiente guardado.']);
    }

    public function plantilla(): BinaryFileResponse
    {
        return Excel::download(new PlantillaDeCoeficientes, 'plantilla-coeficientes.xlsx');
    }

    public function subir(SubirCoeficientesRequest $request): JsonResponse
    {
        $carga = $this->coeficientes->recibir($this->conjunto($request), (int) $request->user()->getKey(), $request->file('archivo'));

        return response()->json(['message' => 'Recibimos tu archivo. Te avisamos cuando termine.', 'data' => CoeficientesDelConjunto::ficha($carga)], 202);
    }

    public function porCorregir(Request $request, int $id): BinaryFileResponse|JsonResponse
    {
        $carga = $this->coeficientes->carga($this->conjunto($request), $id);

        return $carga && $carga->errors !== []
            ? Excel::download(new PlantillaDeCoeficientes($carga->errors), 'coeficientes-por-corregir.xlsx')
            : response()->json(['message' => 'Esa carga no tiene filas por corregir.'], 404);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
