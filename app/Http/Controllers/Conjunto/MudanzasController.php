<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\AjustesDeMudanzasRequest;
use App\Http\Requests\Conjunto\MudanzasDelConjuntoRequest;
use App\Http\Requests\Conjunto\ProgramarMudanzaRequest;
use App\Http\Requests\Conjunto\RechazarReservaRequest;
use App\Http\Requests\User\DiaDeLaZonaRequest;
use App\Models\Conjunto\ComplexMove;
use App\Models\Conjunto\ComplexStaff;
use App\Services\Conjuntos\MudanzasDelConjunto;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

// Las mudanzas las maneja la administración; el celador solo ve las de hoy para abrir.
class MudanzasController extends Controller
{
    public function __construct(private readonly MudanzasDelConjunto $mudanzas) {}

    public function index(MudanzasDelConjuntoRequest $request): JsonResponse
    {
        $tz = (string) config('app.timezone');
        $hoy = Carbon::now($tz)->startOfDay();
        $hasta = $hoy->copy()->addDays(MudanzasDelConjunto::DIAS_POR_DELANTE)->endOfDay();
        [$desde, $estados] = [$hoy, [ComplexMove::CONFIRMADA, ComplexMove::CANCELADA]];

        if ($request->attributes->get('complex_role') === ComplexStaff::CELADOR) {
            [$hasta, $estados] = [$hoy->copy()->endOfDay(), [ComplexMove::CONFIRMADA]];
        } elseif ($request->validated('estado') === ComplexMove::PENDIENTE) {
            [$desde, $estados] = [Carbon::now($tz), [ComplexMove::PENDIENTE]];
        } else {
            $desde = $request->validated('desde') ? Carbon::parse((string) $request->validated('desde'), $tz)->startOfDay() : $desde;
            $hasta = $request->validated('hasta') ? Carbon::parse((string) $request->validated('hasta'), $tz)->endOfDay() : $hasta;
        }

        return response()->json(['data' => $this->mudanzas->lista($this->conjunto($request), $desde, $hasta, $estados)]);
    }

    public function ajustes(Request $request): JsonResponse
    {
        return response()->json(['data' => MudanzasDelConjunto::ajustesParaElPanel($this->mudanzas->ajustes($this->conjunto($request)))]);
    }

    public function guardarAjustes(AjustesDeMudanzasRequest $request): JsonResponse
    {
        $ajustes = $this->mudanzas->guardarAjustes($this->conjunto($request), $request->validated());

        return response()->json(['message' => 'Horario guardado.', 'data' => MudanzasDelConjunto::ajustesParaElPanel($ajustes)]);
    }

    public function turnos(DiaDeLaZonaRequest $request): JsonResponse
    {
        $dia = Carbon::createFromFormat('!Y-m-d', (string) $request->validated('dia'), (string) config('app.timezone'));

        return response()->json(['data' => $this->mudanzas->franjas($this->conjunto($request), $dia)]);
    }

    public function programar(ProgramarMudanzaRequest $request): JsonResponse
    {
        try {
            $m = $this->mudanzas->programa($this->conjunto($request), (int) $request->user()->getKey(), $request->validated());
        } catch (DomainException $e) {
            return $e->getMessage() === MudanzasDelConjunto::CRUCE
                ? response()->json(['message' => 'Ya hay una mudanza en ese turno.'], 409)
                : response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Mudanza anotada.', 'id' => $m->id], 201);
    }

    public function aprobar(Request $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->mudanzas->aprueba($this->conjunto($request), $id, (int) $request->user()->getKey()),
            'Aprobada. Ya le avisamos al apartamento.');
    }

    public function rechazar(RechazarReservaRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->mudanzas->rechaza($this->conjunto($request), $id, (int) $request->user()->getKey(),
            trim((string) $request->validated('motivo')) ?: null), 'Rechazada. Ya le avisamos al apartamento.');
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->mudanzas->cancela($this->conjunto($request), $id, (int) $request->user()->getKey()),
            'Mudanza cancelada. Ya le avisamos al apartamento.');
    }

    /** @param  Closure(): ?ComplexMove  $hacer */
    private function mover(Closure $hacer, string $mensaje): JsonResponse
    {
        try {
            $m = $hacer();
        } catch (DomainException $e) {
            return response()->json([
                'message' => $e->getMessage() === MudanzasDelConjunto::CRUCE ? 'Ya hay una mudanza en ese turno.' : $e->getMessage(),
            ], 409);
        }

        return $m
            ? response()->json(['message' => $mensaje, 'status' => $m->status])
            : response()->json(['message' => 'Esa mudanza no es de tu conjunto.'], 404);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
