<?php

declare(strict_types=1);

namespace App\Http\Controllers\Conjunto;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conjunto\GuardarZonaRequest;
use App\Http\Requests\Conjunto\RechazarReservaRequest;
use App\Http\Requests\Conjunto\ReservarZonaRequest;
use App\Http\Requests\Conjunto\ReservasDelConjuntoRequest;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexStaff;
use App\Services\Conjuntos\ZonasComunes;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;

// Zonas y reservas: las maneja el administrador; el celador solo mira las de hoy para abrir.
class ZonasController extends Controller
{
    public function __construct(private readonly ZonasComunes $zonas) {}

    public function index(Request $request): JsonResponse
    {
        $zonas = $this->zonas->zonas((int) $request->attributes->get('complex_id'));

        return response()->json(['data' => $zonas->map(fn ($z) => ZonasComunes::zonaParaElPanel($z))->values()]);
    }

    public function crear(GuardarZonaRequest $request): JsonResponse
    {
        return $this->guardar($request, null);
    }

    public function editar(GuardarZonaRequest $request, int $id): JsonResponse
    {
        return $this->guardar($request, $id);
    }

    public function reservas(ReservasDelConjuntoRequest $request): JsonResponse
    {
        $tz = (string) config('app.timezone');
        $hoy = Carbon::now($tz)->startOfDay();
        $estados = [ComplexAreaBooking::CONFIRMADA, ComplexAreaBooking::CANCELADA];
        $esCelador = $request->attributes->get('complex_role') === ComplexStaff::CELADOR;
        if (! $esCelador && $request->validated('estado') === ComplexAreaBooking::PENDIENTE) {
            // Las que esperan respuesta salen todas, aunque sean para dentro de dos meses.
            [$desde, $hasta] = [Carbon::now($tz), $hoy->copy()->addDays(ZonasComunes::DIAS_POR_DELANTE)->endOfDay()];
            $estados = [ComplexAreaBooking::PENDIENTE];
        } elseif ($esCelador) {
            [$desde, $hasta] = [$hoy, $hoy->copy()->endOfDay()];
        } else {
            $desde = $request->validated('desde') ? Carbon::parse((string) $request->validated('desde'), $tz)->startOfDay() : $hoy;
            $hasta = $request->validated('hasta') ? Carbon::parse((string) $request->validated('hasta'), $tz)->endOfDay()
                : $hoy->copy()->addDays(14)->endOfDay();
        }

        $zona = $request->validated('area_id');
        $filas = $this->zonas->reservas((int) $request->attributes->get('complex_id'), $desde, $hasta, $zona === null ? null : (int) $zona, $estados);

        return response()->json(['data' => $filas, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()]);
    }

    public function reservar(ReservarZonaRequest $request): JsonResponse
    {
        try {
            $reserva = $this->zonas->reservar((int) $request->attributes->get('complex_id'), (int) $request->user()->user_id, $request->validated());
        } catch (RuntimeException $e) {
            return $e->getMessage() === ZonasComunes::CRUCE
                ? response()->json(['message' => 'Ya hay una reserva en esa zona a esa hora.'], 409)
                : response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Reservado. Le avisamos al apartamento.', 'id' => (int) $reserva->id], 201);
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $reserva = $this->zonas->cancelar((int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id);

        return $reserva
            ? response()->json(['message' => 'Reserva cancelada.', 'status' => $reserva->status])
            : response()->json(['message' => 'Esa reserva no es de tu conjunto.'], 404);
    }

    public function aprobar(Request $request, int $id): JsonResponse
    {
        return $this->responder(fn () => $this->zonas->aprobar(
            (int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id,
        ), 'Aprobada. Ya le avisamos al apartamento.');
    }

    public function rechazar(RechazarReservaRequest $request, int $id): JsonResponse
    {
        return $this->responder(fn () => $this->zonas->rechazar(
            (int) $request->attributes->get('complex_id'), $id, (int) $request->user()->user_id,
            trim((string) $request->validated('motivo')) ?: null,
        ), 'Rechazada. Ya le avisamos al apartamento.');
    }

    /** @param  Closure(): ?ComplexAreaBooking  $hacer */
    private function responder(Closure $hacer, string $mensaje): JsonResponse
    {
        try {
            $reserva = $hacer();
        } catch (RuntimeException $e) {
            return response()->json([
                'message' => $e->getMessage() === ZonasComunes::CRUCE ? 'Esa hora ya está reservada.' : $e->getMessage(),
            ], 409);
        }

        return $reserva
            ? response()->json(['message' => $mensaje, 'status' => $reserva->status])
            : response()->json(['message' => 'Esa reserva no es de tu conjunto.'], 404);
    }

    private function guardar(GuardarZonaRequest $request, ?int $id): JsonResponse
    {
        try {
            $zona = $this->zonas->guardarZona((int) $request->attributes->get('complex_id'), $id, $request->validated());
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return $zona
            ? response()->json(['message' => 'Zona guardada.', 'data' => ZonasComunes::zonaParaElPanel($zona)], $id === null ? 201 : 200)
            : response()->json(['message' => 'Esa zona no es de tu conjunto.'], 404);
    }
}
