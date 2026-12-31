<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AjustesDelCensoRequest;
use App\Http\Requests\Conjunto\CensoDelConjuntoRequest;
use App\Http\Requests\Conjunto\PlacaEnPorteriaRequest;
use App\Http\Requests\Conjunto\RevisarCensoRequest;
use App\Services\Conjuntos\CensoDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// El censo es de la administración; el celador solo pregunta de qué apartamento es una placa.
class CensoController extends Controller
{
    public function __construct(private readonly CensoDelConjunto $censo) {}

    public function index(CensoDelConjuntoRequest $request): JsonResponse
    {
        $id = $this->conjunto($request);

        return response()->json($this->censo->lista($id, $request->validated()) + ['totales' => $this->censo->totales($id), 'topes' => $this->censo->topes($id)]);
    }

    public function ajustes(AjustesDelCensoRequest $request): JsonResponse
    {
        $id = $this->conjunto($request);
        $avisados = $this->censo->guardarTopes($id, array_map(intval(...), $request->validated()));

        return response()->json(['message' => match (true) {
            $avisados === 0 => 'Topes guardados.',
            $avisados === 1 => 'Topes guardados. Le avisamos al apartamento que quedó pasado.',
            default => "Topes guardados. Les avisamos a los {$avisados} apartamentos que quedaron pasados.",
        }, 'avisados' => $avisados, 'data' => $this->censo->topes($id)]);
    }

    public function revisar(RevisarCensoRequest $request, int $id): JsonResponse
    {
        $nota = trim((string) $request->validated('nota')) ?: null;

        return $this->censo->revisa($this->conjunto($request), $id, (int) $request->user()->getKey(), $nota)
            ? response()->json(['message' => $nota === null ? 'Revisado. Ya le avisamos al apartamento.' : 'Le pedimos al apartamento que lo corrija.'])
            : response()->json(['message' => 'Ese censo no es de tu conjunto o el apartamento ya cambió de residentes.'], 404);
    }

    public function placa(PlacaEnPorteriaRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->censo->deQuienEs($this->conjunto($request), (string) $request->validated('placa'))]);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
