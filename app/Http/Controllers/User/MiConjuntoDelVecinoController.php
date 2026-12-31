<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ViveEnElConjunto;
use App\Http\Requests\User\DiaDeLaZonaRequest;
use App\Http\Requests\User\PedirZonaRequest;
use App\Models\Conjunto\ComplexAreaBooking;
use App\Models\Conjunto\ComplexPackage;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Services\Conjuntos\CarteleraDelConjunto;
use App\Services\Conjuntos\MiResidencia;
use App\Services\Conjuntos\ModulosDelConjunto;
use App\Services\Conjuntos\PaquetesDeLaPorteria;
use App\Services\Conjuntos\ZonasComunes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use RuntimeException;

// Lo que el vecino ve de su conjunto; siempre su apartamento, que lo pone la puerta `vive.aqui`.
class MiConjuntoDelVecinoController extends Controller
{
    public function __construct(
        private readonly PaquetesDeLaPorteria $paquetes,
        private readonly CarteleraDelConjunto $cartelera,
        private readonly ZonasComunes $zonas,
    ) {}

    // Sin puerta: a quien no vive en un conjunto le dice que no, y la app no le muestra nada.
    public function index(Request $request, ModulosDelConjunto $modulos): JsonResponse
    {
        $r = MiResidencia::de((int) $request->user()->getKey());
        if ($r === null) {
            return response()->json(['residencia' => null, 'modulos' => [], 'catalogo' => []]);
        }

        $prendidos = $r->confirmada() ? $modulos->prendidos($r->complexId) : [];

        return response()->json([
            'residencia' => [
                'estado' => ComplexUnitMembership::EN_LA_API[$r->estado] ?? null,
                'conjunto' => $r->conjunto, 'torre' => $r->torre, 'apartamento' => $r->apartamento,
            ],
            'modulos' => $prendidos,
            'catalogo' => $r->confirmada() ? $modulos->paraElVecino($r->complexId) : [],
            'paquetes_por_recoger' => in_array(ModulosDelConjunto::PAQUETES, $prendidos, true)
                ? $this->paquetes->cuantosEsperan($r->complexId, $r->unidadId, $r->desde) : 0,
        ]);
    }

    public function paquetes(Request $request): JsonResponse
    {
        $r = $this->residencia($request);
        $filas = $this->paquetes->lista($r->complexId, null, null, $r->unidadId, $r->desde);

        return response()->json([
            'en_porteria' => array_values(array_filter($filas, fn ($p) => $p['status'] === ComplexPackage::EN_PORTERIA)),
            'anteriores' => array_values(array_filter($filas, fn ($p) => $p['status'] !== ComplexPackage::EN_PORTERIA)),
        ]);
    }

    public function comunicados(Request $request): JsonResponse
    {
        $r = $this->residencia($request);

        return response()->json(['data' => $this->cartelera->paraElVecino($r->complexId, $r->torre, $r->unidadId)]);
    }

    public function zonas(Request $request): JsonResponse
    {
        $zonas = $this->zonas->zonas($this->residencia($request)->complexId)->where('is_active', true);

        return response()->json(['data' => $zonas->map(fn ($z) => ZonasComunes::zonaParaElPanel($z))->values()]);
    }

    public function horas(DiaDeLaZonaRequest $request, int $id): JsonResponse
    {
        $dia = Carbon::createFromFormat('!Y-m-d', (string) $request->validated('dia'), (string) config('app.timezone'));
        $franjas = $this->zonas->franjas($this->residencia($request)->complexId, $id, $dia);

        return $franjas === null
            ? response()->json(['message' => 'Esa zona no existe o está cerrada.'], 404)
            : response()->json(['data' => $franjas]);
    }

    public function reservas(Request $request): JsonResponse
    {
        $r = $this->residencia($request);

        return response()->json(['data' => $this->zonas->deLaUnidad($r->complexId, $r->unidadId, $r->desde)]);
    }

    public function pedir(PedirZonaRequest $request): JsonResponse
    {
        $r = $this->residencia($request);
        try {
            $reserva = $this->zonas->pedir(
                $r->complexId, $r->unidadId, (int) $request->user()->getKey(), (int) $request->validated('area_id'),
                Carbon::parse((string) $request->validated('starts_at')), trim((string) $request->validated('note')) ?: null,
            );
        } catch (RuntimeException $e) {
            return $e->getMessage() === ZonasComunes::CRUCE
                ? response()->json(['message' => 'Alguien acaba de reservar esa hora. Escoge otra.'], 409)
                : response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $reserva->status === ComplexAreaBooking::CONFIRMADA ? 'Reservado.'
                : 'Solicitud enviada. Te avisamos cuando la administración responda.',
            'id' => (int) $reserva->id, 'status' => $reserva->status,
        ], 201);
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $r = $this->residencia($request);
        $suya = ComplexAreaBooking::where('complex_id', $r->complexId)->where('complex_unit_id', $r->unidadId)
            ->where('created_at', '>=', $r->desde)->whereKey($id)->first();
        if (! $suya) {
            return response()->json(['message' => 'Esa reserva no es de tu apartamento.'], 404);
        }
        if ($suya->starts_at->isPast() || ! in_array($suya->status, ComplexAreaBooking::VIVAS, true)) {
            return response()->json(['message' => 'Esa reserva ya no se puede cancelar.'], 409);
        }
        $this->zonas->cancelar($r->complexId, $id, (int) $request->user()->getKey());

        return response()->json(['message' => 'Reserva cancelada.']);
    }

    private function residencia(Request $request): MiResidencia
    {
        return $request->attributes->get(ViveEnElConjunto::ATRIBUTO);
    }
}
