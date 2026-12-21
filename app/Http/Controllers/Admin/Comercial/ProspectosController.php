<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Comercial;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\Comercial\AnotarEnProspectoRequest;
use App\Http\Requests\Admin\Comercial\CaptarProspectoRequest;
use App\Http\Requests\Admin\Comercial\EditarProspectoRequest;
use App\Models\Comercial\Prospect;
use App\Models\Operacion\LandingRequest;
use App\Queries\ProspectosDelPanel;
use App\Services\Comercial\Captacion;
use App\Support\ListadoPaginado;
use App\Support\RangoDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProspectosController extends Controller
{
    public function __construct(
        private readonly Captacion $captacion,
        private readonly ProspectosDelPanel $prospectos,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $rango = RangoDeFechas::opcional($request);
        $q = $this->prospectos->visiblesPara($request->user())
            ->when($request->query('tipo'), fn (Builder $w, $v) => $w->where('p.kind', $v))
            ->when($request->integer('promoter_id'), fn (Builder $w, $v) => $w->where('p.promoter_id', $v))
            ->when($request->integer('complex_id'), fn (Builder $w, $v) => $w->where('p.complex_id', $v))
            ->when($rango, fn (Builder $w, $v) => $w->whereBetween('p.captured_at', $v))
            ->when($request->query('seguimiento') === 'hoy', fn (Builder $w) => ProspectosDelPanel::paraHoy($w));

        // El conteo por etapa va sin el filtro de etapa: son las pestañas de la lista.
        $porEtapa = DB::query()->fromSub(clone $q, 't')->groupBy('stage')->selectRaw('stage, count(*) as n')->pluck('n', 'stage');

        $q->when($request->query('etapa'), fn (Builder $w, $v) => $w->where('p.stage', $v));
        // Siempre por páginas: son datos personales y la lista crece todos los días.
        $request->query->set('page', $request->query('page', '1'));

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            ['p.name', 'p.phone', 'p.email', 'p.business_name', 'p.neighborhood', 'c.name'],
            ['captured_at' => 'p.captured_at', 'name' => 'p.name', 'stage' => 'p.stage', 'registered_at' => 'p.registered_at', 'next_contact_at' => 'p.next_contact_at'],
            'captured_at',
            'desc',
            fn () => ['por_etapa' => $porEtapa, 'total' => (int) $porEtapa->sum()],
        ));
    }

    // El contador del menú: solo los de quien pregunta, con la misma regla de la lista.
    public function paraHoy(Request $request): JsonResponse
    {
        return response()->json(['total' => ProspectosDelPanel::paraHoy($this->prospectos->visiblesPara($request->user()))->count()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $prospecto = $this->visible($request, $id);

        return response()->json([
            'prospecto' => $this->prospectos->fila($prospecto->id),
            'eventos' => $this->prospectos->eventos($prospecto->id),
        ]);
    }

    public function store(CaptarProspectoRequest $request): JsonResponse
    {
        $datos = $request->validated();

        // Repartir y atribuir a un impulsador mueve comisiones: solo quien dirige el área.
        if (isset($datos['assigned_to']) || isset($datos['promoter_id'])) {
            $this->exigirGerencia($request);
        }
        $this->exigirAsesor($datos['assigned_to'] ?? null);

        [$prospecto, $duplicado] = $this->captacion->registrar(
            $datos, $request->user(), isset($datos['promoter_id']) ? (int) $datos['promoter_id'] : null,
        );

        return response()->json(['prospecto' => $this->prospectos->paraQuienCapta($prospecto, $datos, $request->user()), 'duplicado' => $duplicado], 201);
    }

    public function update(EditarProspectoRequest $request, int $id): JsonResponse
    {
        $prospecto = $this->visible($request, $id);
        $cambios = $request->validated();

        if (array_key_exists('assigned_to', $cambios) && (int) $cambios['assigned_to'] !== (int) $prospecto->assigned_to) {
            $this->exigirGerencia($request);
            $this->exigirAsesor($cambios['assigned_to']);
        }

        $this->captacion->cambiar($prospecto, $cambios, $request->user());

        return response()->json(['prospecto' => $this->prospectos->fila($prospecto->id)]);
    }

    public function anotar(AnotarEnProspectoRequest $request, int $id): JsonResponse
    {
        $prospecto = $this->visible($request, $id);
        $evento = $this->captacion->anotar($prospecto, $request->validated('type'), $request->validated('note'), $request->user());

        return response()->json(['evento' => $evento], 201);
    }

    public function desdeSolicitud(Request $request, int $solicitudId): JsonResponse
    {
        $prospecto = $this->captacion->desdeSolicitud(LandingRequest::findOrFail($solicitudId), $request->user());

        return response()->json(['prospecto' => $this->prospectos->fila($prospecto->id)], 201);
    }

    public function asesores(): JsonResponse
    {
        return response()->json($this->personalComercial()->orderBy('u.name')->get(['u.id', 'u.name']));
    }

    // 404 y no 403: a quien no le toca un prospecto no se le confirma que existe.
    private function visible(Request $request, int $id): Prospect
    {
        abort_unless($this->prospectos->visiblesPara($request->user())->where('p.id', $id)->exists(), 404, 'Prospecto no encontrado.');

        return Prospect::findOrFail($id);
    }

    private function exigirGerencia(Request $request): void
    {
        abort_unless(ProspectosDelPanel::veTodos($request->user()), 403, 'Solo la gerencia comercial asigna prospectos.');
    }

    private function exigirAsesor(mixed $userId): void
    {
        abort_if($userId !== null && ! $this->personalComercial()->where('u.id', $userId)->exists(), 422, 'Esa persona no es del área comercial.');
    }

    private function personalComercial(): Builder
    {
        return DB::table('users as u')->join('areas as a', 'a.id', '=', 'u.area_id')
            ->whereIn('a.code', ['comercial', 'asesores_comerciales'])->where('u.status', 1);
    }
}
