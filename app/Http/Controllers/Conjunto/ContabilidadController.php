<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Exports\Conjunto\InformeContableExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\CategoriaContableRequest;
use App\Http\Requests\Conjunto\MesContableRequest;
use App\Http\Requests\Conjunto\MotivoDelPagoRequest;
use App\Http\Requests\Conjunto\MovimientoContableRequest;
use App\Http\Requests\Conjunto\MovimientosContablesRequest;
use App\Http\Requests\Conjunto\PresupuestoDelConjuntoRequest;
use App\Http\Requests\Conjunto\QuienVeLasCuentasRequest;
use App\Services\Conjuntos\ContabilidadDelConjunto;
use App\Support\PdfDeMarca;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

// Ingresos, gastos y presupuesto. Solo la administración.
class ContabilidadController extends Controller
{
    public function __construct(private readonly ContabilidadDelConjunto $cuentas) {}

    public function index(MovimientosContablesRequest $request): JsonResponse
    {
        return response()->json($this->cuentas->lista($this->conjunto($request), $request->validated()));
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $uno = $this->cuentas->uno($this->conjunto($request), $id);

        return $uno === null ? $this->noEsta() : response()->json(['data' => $uno]);
    }

    public function anotar(MovimientoContableRequest $request): JsonResponse
    {
        return $this->intentar(fn () => $this->cuentas->anotar($this->conjunto($request), $this->quien($request), $request->safe()->except('supports'), array_values($request->file('supports', []))), 'Anotado.', 201);
    }

    public function corregir(MovimientoContableRequest $request, int $id): JsonResponse
    {
        return $this->intentar(fn () => $this->cuentas->corregir($this->conjunto($request), $id, $request->safe()->except('supports')), 'Corregido.');
    }

    public function anular(MotivoDelPagoRequest $request, int $id): JsonResponse
    {
        return $this->intentar(fn () => $this->cuentas->anular($this->conjunto($request), $id, $this->quien($request), (string) $request->validated('motivo')), 'Anulado. Ya no suma en el mes.');
    }

    public function crearCategoria(CategoriaContableRequest $request): JsonResponse
    {
        return $this->intentar(fn () => $this->cuentas->crearCategoria($this->conjunto($request), $request->safe()->only(['kind', 'name'])), 'Categoría agregada.', 201);
    }

    public function cambiarCategoria(CategoriaContableRequest $request, int $id): JsonResponse
    {
        return $this->intentar(fn () => $this->cuentas->cambiarCategoria($this->conjunto($request), $id, $request->safe()->only(['name', 'is_active'])), 'Categoría guardada.');
    }

    public function presupuesto(Request $request, int $anio): JsonResponse
    {
        return response()->json(['data' => $this->cuentas->presupuesto($this->conjunto($request), $anio)]);
    }

    public function guardarPresupuesto(PresupuestoDelConjuntoRequest $request): JsonResponse
    {
        return $this->intentar(function () use ($request) {
            $this->cuentas->guardarPresupuesto($this->conjunto($request), (int) $request->validated('year'), $request->validated('items'));

            return true;
        }, 'Presupuesto guardado.');
    }

    public function cerrar(MesContableRequest $request): JsonResponse
    {
        return $this->intentar(function () use ($request) {
            $this->cuentas->cerrar($this->conjunto($request), $this->quien($request), (string) $request->validated('mes'));

            return true;
        }, 'Mes cerrado. Ya no se puede cambiar nada de ese mes.');
    }

    public function reabrir(MesContableRequest $request): JsonResponse
    {
        return $this->intentar(function () use ($request) {
            $this->cuentas->reabrir($this->conjunto($request), $this->quien($request), (string) $request->validated('mes'));

            return true;
        }, 'Mes abierto otra vez. Queda anotado quién lo reabrió.');
    }

    public function ajustes(QuienVeLasCuentasRequest $request): JsonResponse
    {
        $si = $request->boolean('los_vecinos_lo_ven');
        $this->cuentas->dejarVer($this->conjunto($request), $si);

        return response()->json(['message' => $si ? 'Los vecinos ven el resumen de los meses cerrados.' : 'Los vecinos ya no ven las cuentas.']);
    }

    public function informe(MesContableRequest $request): Response|BinaryFileResponse|JsonResponse
    {
        $mes = (string) $request->validated('mes');
        try {
            $datos = $this->cuentas->paraElInforme($this->conjunto($request), $mes);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }
        if ($request->validated('formato') === 'xlsx') {
            return Excel::download(new InformeContableExport($datos), "cuentas-{$mes}.xlsx");
        }

        return response(PdfDeMarca::generar(fn () => view('documentos.informe-contable', ['d' => $datos])->render(), pie: "Ingresos y gastos · {$datos['conjunto']}"), 200,
            ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"cuentas-{$mes}.pdf\"", 'Cache-Control' => 'private, no-store']);
    }

    /** @param  Closure(): mixed  $hacer */
    private function intentar(Closure $hacer, string $mensaje, int $estado = 200): JsonResponse
    {
        try {
            $r = $hacer();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $r === null ? $this->noEsta() : response()->json(['message' => $mensaje], $estado);
    }

    private function noEsta(): JsonResponse
    {
        return response()->json(['message' => 'Eso no es de tu conjunto.'], 404);
    }

    private function quien(Request $request): int
    {
        return (int) $request->user()->getKey();
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
