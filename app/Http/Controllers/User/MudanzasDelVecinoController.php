<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\DiaDeLaZonaRequest;
use App\Http\Requests\User\PedirMudanzaRequest;
use App\Models\Conjunto\ComplexMove;
use App\Services\Conjuntos\MiResidencia;
use App\Services\Conjuntos\MudanzasDelConjunto;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// El vecino aparta turno para el trasteo de su apartamento.
class MudanzasDelVecinoController extends Controller
{
    public function __construct(private readonly MudanzasDelConjunto $mudanzas) {}

    public function index(Request $request): JsonResponse
    {
        $r = $this->residencia($request);

        return response()->json([
            'data' => $this->mudanzas->delVecino($r),
            'ajustes' => MudanzasDelConjunto::ajustesParaElPanel($this->mudanzas->ajustes($r->complexId)),
        ]);
    }

    public function turnos(DiaDeLaZonaRequest $request): JsonResponse
    {
        $dia = Carbon::createFromFormat('!Y-m-d', (string) $request->validated('dia'), (string) config('app.timezone'));

        return response()->json(['data' => $this->mudanzas->franjas($this->residencia($request)->complexId, $dia)]);
    }

    public function store(PedirMudanzaRequest $request): JsonResponse
    {
        try {
            $m = $this->mudanzas->pide($this->residencia($request), (int) $request->user()->getKey(), $request->validated());
        } catch (DomainException $e) {
            return $e->getMessage() === MudanzasDelConjunto::CRUCE
                ? response()->json(['message' => 'Alguien acaba de tomar ese turno. Escoge otro.'], 409)
                : response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $m->status === ComplexMove::CONFIRMADA ? 'Mudanza confirmada.'
                : 'Solicitud enviada. Te avisamos cuando la administración responda.',
            'id' => $m->id, 'status' => $m->status,
        ], 201);
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $r = $this->residencia($request);
        try {
            $m = $this->mudanzas->cancela($r->complexId, $id, (int) $request->user()->getKey(), $r);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $m
            ? response()->json(['message' => 'Mudanza cancelada.'])
            : response()->json(['message' => 'Esa mudanza no es de tu apartamento.'], 404);
    }

    private function residencia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }
}
