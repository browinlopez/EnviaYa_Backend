<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\ApartamentosDeLaCuotaRequest;
use App\Http\Requests\Conjunto\CobrarElMesRequest;
use App\Http\Requests\Conjunto\CobroFijoRequest;
use App\Http\Requests\Conjunto\CuotaDelApartamentoRequest;
use App\Http\Requests\Conjunto\CuotaDelConjuntoRequest;
use App\Http\Requests\Conjunto\MoraDelConjuntoRequest;
use App\Http\Requests\Conjunto\MotivoDelPagoRequest;
use App\Http\Requests\Conjunto\TasaDeMoraRequest;
use App\Models\Conjunto\ComplexChargeRun;
use App\Services\Conjuntos\CobrosDelConjunto;
use App\Services\Conjuntos\CuotasDelConjunto;
use App\Services\Conjuntos\InteresesDeMora;
use Carbon\CarbonImmutable;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// La cuota que se cobra sola. Solo la administración.
class CuotasController extends Controller
{
    public function __construct(private readonly CuotasDelConjunto $cuotas, private readonly InteresesDeMora $intereses, private readonly CobrosDelConjunto $cobros) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->cuotas->resumen($this->conjunto($request))]);
    }

    public function apartamentos(ApartamentosDeLaCuotaRequest $request): JsonResponse
    {
        return response()->json($this->cuotas->apartamentos($this->conjunto($request), $request->validated()));
    }

    public function guardar(CuotaDelConjuntoRequest $request): JsonResponse
    {
        return $this->hacer(fn () => $this->cuotas->guardar($this->conjunto($request), $request->validated())->is_on
            ? 'Listo. La cuota se cobra sola cada mes.' : 'Guardado. La cuota no se cobra sola.');
    }

    public function mora(MoraDelConjuntoRequest $request): JsonResponse
    {
        return $this->hacer(function () use ($request) {
            $si = $request->boolean('late_on');
            $this->intereses->guardar($this->conjunto($request), $si, (int) $request->validated('grace_days'));

            return $si ? 'Listo. Los intereses corren desde el mes que viene.' : 'Ya no se cobran intereses.';
        });
    }

    public function tasa(TasaDeMoraRequest $request): JsonResponse
    {
        return $this->hacer(function () use ($request) {
            $this->intereses->ponerTasa($this->conjunto($request), (string) $request->validated('period'), (float) $request->validated('rate'));

            return 'Tasa guardada.';
        });
    }

    public function apartamento(CuotaDelApartamentoRequest $request): JsonResponse
    {
        return $this->hacer(function () use ($request) {
            $d = $request->validated();
            $this->cuotas->ponerAMano($this->conjunto($request), (string) $d['tower'], (string) $d['apartment'], $d['amount'] === null ? null : (float) $d['amount']);

            return 'Guardado. Vale desde el próximo cobro.';
        });
    }

    public function agregarFijo(CobroFijoRequest $request): JsonResponse
    {
        return $this->hacer(function () use ($request) {
            $d = $request->validated();
            $this->cuotas->agregarFijo($this->conjunto($request), (string) $d['tower'], (string) $d['apartment'], trim((string) $d['concept']), (float) $d['amount']);

            return 'Agregado. Se cobra cada mes con la cuota.';
        }, 201);
    }

    public function quitarFijo(Request $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->cuotas->quitarFijo($this->conjunto($request), $id) ? 'Quitado. Ya no se cobra.' : null);
    }

    public function cobrar(CobrarElMesRequest $request): JsonResponse
    {
        return $this->hacer(function () use ($request) {
            $mes = CarbonImmutable::parse($request->validated('period').'-01', (string) config('app.timezone'));
            $actual = CarbonImmutable::now((string) config('app.timezone'))->startOfMonth();
            if ($mes->greaterThan($actual) || $mes->lessThan($actual->subMonth())) {
                throw new DomainException('Solo se puede cobrar este mes o el anterior.');
            }
            $servicio = $request->validated('kind') === ComplexChargeRun::CUOTA ? $this->cuotas : $this->intereses;
            $r = $servicio->cobrar($this->conjunto($request), $mes, (int) $request->user()->getKey());

            return $r?->status === ComplexChargeRun::HECHO ? "Cobrado a {$r->units} ".($r->units === 1 ? 'apartamento.' : 'apartamentos.') : (string) $r?->note;
        });
    }

    public function anularElMes(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->cobros->anularElMes($this->conjunto($request), $id, (string) $request->validated('motivo')) ? 'Cobro anulado. Ya no cuenta en ningún apartamento.' : null);
    }

    public function anular(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->hacer(fn () => $this->cobros->anular($this->conjunto($request), $id, (string) $request->validated('motivo')) ? 'Cobro anulado.' : null);
    }

    /** @param  Closure(): ?string  $que */
    private function hacer(Closure $que, int $codigo = 200): JsonResponse
    {
        try {
            $mensaje = $que();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $mensaje === null ? response()->json(['message' => 'No está en tu conjunto.'], 404) : response()->json(['message' => $mensaje], $codigo);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
