<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\LlamadosDelConjuntoRequest;
use App\Http\Requests\Conjunto\RegistrarLlamadoRequest;
use App\Http\Requests\Conjunto\TextoDelLlamadoRequest;
use App\Models\Conjunto\ComplexIncident;
use App\Services\Conjuntos\ConvivenciaDelConjunto;
use Closure;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Los llamados de convivencia: solo la administración, nunca el celador ni VeciPa'Ya.
class ConvivenciaController extends Controller
{
    private const POR_PAGINA = 25;

    public function __construct(private readonly ConvivenciaDelConjunto $convivencia) {}

    public function index(LlamadosDelConjuntoRequest $request): JsonResponse
    {
        $bandeja = $this->convivencia->bandeja($this->conjunto($request), $request->validated());
        $cifras = $this->convivencia->cifras($bandeja);
        $estado = $request->validated('estado');
        $total = $estado ? $cifras[$estado] : array_sum($cifras);
        $porPagina = (int) ($request->validated('per_page') ?? self::POR_PAGINA);
        $pagina = (int) ($request->validated('page') ?? 1);

        return response()->json([
            'data' => $this->convivencia->filas($bandeja->when($estado, fn ($q) => $q->where('l.status', $estado))->forPage($pagina, $porPagina)),
            'cifras' => $cifras,
            'meta' => ['total' => $total, 'page' => $pagina, 'per_page' => $porPagina, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $llamado = $this->convivencia->uno($this->conjunto($request), $id);

        return $llamado
            ? response()->json(['data' => ConvivenciaDelConjunto::resumen($llamado) + $this->convivencia->conversacion($llamado)])
            : $this->noEsDeAqui();
    }

    public function registrar(RegistrarLlamadoRequest $request): JsonResponse
    {
        try {
            $r = $this->convivencia->registrar(
                $this->conjunto($request), (int) $request->user()->getKey(), $request->validated(), array_values($request->file('photos') ?? []),
            );
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $r['avisados'] > 0
                ? 'Llamado enviado. Ya le avisamos al apartamento.'
                : 'Llamado guardado, pero en ese apartamento nadie usa la app todavía: avísales por otro medio.',
            'id' => $r['llamado']->id, 'code' => $r['llamado']->code, 'avisados' => $r['avisados'],
        ], 201);
    }

    public function escribir(TextoDelLlamadoRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->convivencia->escribeLaAdministracion(
            $this->conjunto($request), $id, (int) $request->user()->getKey(), (string) $request->validated('body'),
        ), 'Mensaje enviado.');
    }

    public function cerrar(TextoDelLlamadoRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->convivencia->cerrar($this->conjunto($request), $id, (string) $request->validated('body')), 'Llamado cerrado.');
    }

    public function anular(TextoDelLlamadoRequest $request, int $id): JsonResponse
    {
        return $this->mover(fn () => $this->convivencia->anular($this->conjunto($request), $id, (string) $request->validated('body')), 'Llamado anulado. El apartamento ya no lo ve.');
    }

    /** @param  Closure(): ?ComplexIncident  $hacer */
    private function mover(Closure $hacer, string $mensaje): JsonResponse
    {
        try {
            $llamado = $hacer();
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        }

        return $llamado ? response()->json(['message' => $mensaje, 'status' => $llamado->status]) : $this->noEsDeAqui();
    }

    private function noEsDeAqui(): JsonResponse
    {
        return response()->json(['message' => 'Ese llamado no es de tu conjunto.'], 404);
    }

    private function conjunto(Request $request): int
    {
        return (int) $request->attributes->get('complex_id');
    }
}
