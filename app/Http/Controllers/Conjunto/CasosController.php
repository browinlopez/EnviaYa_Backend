<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\CasosDelConjuntoRequest;
use App\Http\Requests\Conjunto\EstadoDelCasoRequest;
use App\Http\Requests\Conjunto\ResponderCasoRequest;
use App\Models\Conjunto\ComplexCase;
use App\Services\Conjuntos\CasosDelConjunto;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// La bandeja de PQRS del conjunto: solo la administración, nunca el celador ni VeciPa'Ya.
class CasosController extends Controller
{
    private const POR_PAGINA = 25;

    public function __construct(private readonly CasosDelConjunto $casos) {}

    public function index(CasosDelConjuntoRequest $request): JsonResponse
    {
        $complexId = $this->conjunto($request);
        $bandeja = $this->casos->bandeja($complexId, $request->validated());
        // Las cifras van antes del estado: cada una es también el botón que lo filtra.
        $cifras = $this->casos->cifras($bandeja);
        $estado = $request->validated('estado');
        $total = $estado ? $cifras[$estado] : array_sum($cifras);
        $porPagina = (int) ($request->validated('per_page') ?? self::POR_PAGINA);
        $pagina = (int) ($request->validated('page') ?? 1);

        return response()->json([
            'data' => $this->casos->filas($bandeja->when($estado, fn ($q) => $q->where('c.status', $estado))->forPage($pagina, $porPagina)),
            'cifras' => $cifras,
            'torres' => DB::table('complex_cases as c')->join('complex_units as u', 'u.id', '=', 'c.complex_unit_id')
                ->join('complex_towers as t', 't.id', '=', 'u.tower_id')->where('c.complex_id', $complexId)
                ->distinct()->orderBy('t.code')->pluck('t.code'),
            'meta' => [
                'total' => $total, 'page' => $pagina, 'per_page' => $porPagina, 'last_page' => max(1, (int) ceil($total / $porPagina)),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $caso = ComplexCase::where('complex_id', $this->conjunto($request))->whereKey($id)->first();

        return $caso
            ? response()->json(['data' => CasosDelConjunto::resumen($caso) + $this->casos->conversacion($caso)])
            : $this->noEsDeAqui();
    }

    public function responder(ResponderCasoRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->casos->respondeLaAdministracion(
            $this->conjunto($request), $id, (int) $request->user()->getKey(), (string) $request->validated('body'), $request->validated('estado'),
        ), 'Respuesta enviada. Ya le avisamos al vecino.');
    }

    public function estado(EstadoDelCasoRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->casos->cambiarEstado(
            $this->conjunto($request), $id, (string) $request->validated('estado'),
        ), 'Estado cambiado. Ya le avisamos al vecino.');
    }

    /** @param  Closure(): ?ComplexCase  $hacer */
    private function mover(Closure $hacer, string $mensaje): JsonResponse
    {
        try {
            $caso = $hacer();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $caso ? response()->json(['message' => $mensaje, 'status' => $caso->status]) : $this->noEsDeAqui();
    }

    private function noEsDeAqui(): JsonResponse
    {
        return response()->json(['message' => 'Ese caso no es de tu conjunto.'], 404);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
