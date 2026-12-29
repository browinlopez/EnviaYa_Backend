<?php

declare(strict_types=1);

namespace App\Http\Controllers\User;

use App\Http\Controllers\Controller;
use App\Http\Requests\User\CrearInvitacionDeVisitaRequest;
use App\Models\Conjunto\InvitacionDeVisita;
use App\Models\Conjunto\RegistroDeVisita;
use App\Services\Conjuntos\InvitacionesDeVisita;
use App\Support\FechaIso;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// Cada quien ve solo las invitaciones que hizo, y de sus invitados el nombre y si llegaron.
class InvitacionesDeVisitaController extends Controller
{
    public function __construct(private readonly InvitacionesDeVisita $invitaciones) {}

    /** El mes completo: los días que se pintan en el calendario y la lista de cada día. */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['mes' => 'nullable|date_format:Y-m']);
        $mes = CarbonImmutable::createFromFormat('!Y-m', (string) ($request->query('mes') ?: now()->format('Y-m')))
            ?: CarbonImmutable::now()->startOfMonth();
        $userId = (int) $request->user()->user_id;

        $filas = InvitacionDeVisita::with(['unit.tower', 'registros'])->where('user_id', $userId)
            ->whereBetween('visit_date', [$mes->toDateString(), $mes->endOfMonth()->toDateString()])
            ->orderBy('visit_date')->orderBy('id')->get();

        return response()->json([
            'mes' => $mes->format('Y-m'),
            // Los días anulados no se pintan: ese día no hubo visita.
            'dias' => $filas->whereNull('cancelled_at')->map(fn ($i) => $i->visit_date->toDateString())->unique()->values(),
            'data' => $this->fichas($filas),
            'apartamentos' => $this->invitaciones->apartamentosDe($userId),
        ]);
    }

    public function store(CrearInvitacionDeVisitaRequest $request): JsonResponse
    {
        try {
            $i = $this->invitaciones->crear(
                (int) $request->user()->user_id, (int) $request->validated('unit_id'),
                CarbonImmutable::parse((string) $request->validated('visit_date')),
                trim((string) $request->validated('title')) ?: null,
            );
        } catch (RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Listo. Envíale el enlace a tu visita.',
            'invitacion' => $this->fichas(collect([$i->load(['unit.tower', 'registros'])]))[0],
        ], 201);
    }

    public function anular(Request $request, int $id): JsonResponse
    {
        $i = InvitacionDeVisita::where('user_id', (int) $request->user()->user_id)->find($id);
        if (! $i) {
            return response()->json(['message' => 'Esa invitación no es tuya.'], 404);
        }
        if ($i->estado() !== InvitacionDeVisita::VIGENTE) {
            return response()->json(['message' => 'Esa invitación ya no está vigente.'], 409);
        }
        $i->update(['cancelled_at' => now()]);

        return response()->json(['message' => 'Invitación anulada. El enlace ya no sirve.']);
    }

    /**
     * @param  Collection<int, InvitacionDeVisita>  $filas
     * @return list<array<string, mixed>>
     */
    private function fichas(Collection $filas): array
    {
        $nombres = DB::table('residential_complexes')->whereIn('id', $filas->pluck('complex_id'))->pluck('name', 'id');
        $entradas = InvitacionesDeVisita::entradasDe($filas->flatMap(fn ($i) => $i->registros->pluck('id')));

        return $filas->map(fn (InvitacionDeVisita $i) => [
            'id' => $i->id, 'title' => $i->title, 'visit_date' => $i->visit_date->toDateString(),
            'complex_name' => $nombres[$i->complex_id] ?? null,
            'tower' => $i->unit?->tower?->code, 'apartment' => $i->unit?->unit_code,
            'status' => $i->estado(), 'url' => InvitacionesDeVisita::enlace($i),
            'people' => $i->registros->sortBy('id')->values()->map(fn (RegistroDeVisita $r) => [
                'id' => $r->id, 'name' => $r->name, 'vehicle' => $r->vehicle,
                'status' => InvitacionesDeVisita::estadoDe($entradas[$r->id] ?? null, $i),
                'entered_at' => FechaIso::de($entradas[$r->id]->created_at ?? null),
                'exited_at' => FechaIso::de($entradas[$r->id]->exited_at ?? null),
            ])->all(),
        ])->values()->all();
    }
}
