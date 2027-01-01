<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ActualizarPqrsRequest;
use App\Http\Requests\Admin\AnotarEnPqrsRequest;
use App\Http\Requests\Admin\CrearPqrsRequest;
use App\Http\Requests\Admin\FiltrarPqrsRequest;
use App\Models\Operacion\Pqrs;
use App\Models\Operacion\PqrsNote;
use App\Queries\HistorialDelRegistro;
use App\Services\FotosDeCasos;
use App\Services\Identidad\RolesDelUsuario;
use App\Support\FiltroDeFechas;
use App\Support\PaginaOpcional;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class PqrsApiController extends Controller
{
    public function pqrs(FiltrarPqrsRequest $request)
    {
        $q = Pqrs::query()
            ->leftJoin('users as u', 'u.id', '=', 'support_requests.user_id')
            ->leftJoin('users as a', 'a.id', '=', 'support_requests.assigned_to')
            ->leftJoin('businesses as b', 'b.id', '=', 'support_requests.business_id')
            ->orderByDesc('support_requests.id');

        if ($request->filled('state')) {
            $q->where('support_requests.status', (int) $request->query('state'));
        }

        // Las abiertas o en gestión que nadie tomó: lo que el Inicio pide repartir.
        if ($request->boolean('sin_asignar')) {
            $q->whereIn('support_requests.status', [Pqrs::ABIERTO, Pqrs::EN_GESTION])
                ->whereNull('support_requests.assigned_to');
        }

        if ($request->filled('type')) {
            $q->where('support_requests.type', Pqrs::enIngles(Pqrs::TIPOS_V3, (string) $request->query('type')));
        }

        // La lista va por fecha de radicado; las cifras de pendientes no, porque son trabajo por hacer.
        $rango = RangoDeFechas::delPanel($request);
        RangoDeFechas::recortar($q, $rango, 'support_requests.created_at');
        $pendientes = fn () => Pqrs::query();

        [$filas, $meta] = PaginaOpcional::filas($request, $q->select([
            'support_requests.*',
            'u.name as user_name',
            'a.name as assignee_name',
            'b.name as business_name',
        ]));

        return response()->json(PaginaOpcional::conMeta([
            'data' => $filas->each(fn ($p) => $p->overdue = $p->vencido()),
            'summary' => [
                'abiertos' => $pendientes()->where('status', Pqrs::ABIERTO)->count(),
                'en_gestion' => $pendientes()->where('status', Pqrs::EN_GESTION)->count(),
                'sin_asignar' => $pendientes()->whereIn('status', [Pqrs::ABIERTO, Pqrs::EN_GESTION])
                    ->whereNull('assigned_to')->count(),
                'vencidos' => $pendientes()->whereIn('status', [Pqrs::ABIERTO, Pqrs::EN_GESTION])
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->count(),
                // Con fechas elegidas, los resueltos en ellas; sin fechas, los del mes en curso.
                'resueltos_mes' => ($rango
                    ? RangoDeFechas::recortar(Pqrs::where('status', '>=', Pqrs::RESUELTO), $rango, 'resolved_at')
                    : FiltroDeFechas::elMes(
                        Pqrs::where('status', '>=', Pqrs::RESUELTO),
                        'resolved_at', (int) now()->year, (int) now()->month,
                    ))->count(),
                'plazos' => Pqrs::PLAZOS,
            ],
        ], $meta));
    }

    public function showPqrs($id)
    {
        $p = Pqrs::with([
            'notes.author:id,name', 'user:id,name', 'business:id,name', 'assignee:id,name',
            'domiciliary:id,user_id', 'domiciliary.user:id,name',
        ])->findOr($id, fn () => abort(404, 'El PQRS no existe.'));

        // Solo los nombres: la ficha del domiciliario trae su documento y no hace falta aquí.
        return response()->json(array_merge($p->makeHidden(['user', 'business', 'domiciliary', 'assignee'])->toArray(), [
            'user_name' => $p->user?->name,
            'business_name' => $p->business?->name,
            'domiciliary_name' => $p->domiciliary?->user?->name,
            'assignee_name' => $p->assignee?->name,
            'photos' => app(FotosDeCasos::class)->de(FotosDeCasos::DE_LA_APP, (int) $p->getKey()),
        ]));
    }

    /** Quién cambió el estado, el responsable o la respuesta: las notas a mano no lo cuentan todo. */
    public function historialPqrs(int $id): JsonResponse
    {
        Pqrs::findOr($id, fn () => abort(404, 'El PQRS no existe.'));

        return response()->json(HistorialDelRegistro::sePuedeLeer()
            ? ['data' => HistorialDelRegistro::de(Pqrs::class, $id)]
            : ['data' => [], 'unavailable' => true]);
    }

    public function storePqrs(CrearPqrsRequest $request)
    {
        $datos = $request->validated();

        $prioridad = $datos['priority'] ?? 'media';

        $datos['code'] = Pqrs::siguienteRadicado();
        // El plazo se fija al radicar y no se recalcula: subirle la urgencia a
        // un caso atrasado no puede hacerlo aparecer como si estuviera a tiempo.
        $datos['due_at'] = now()->addDays(Pqrs::PLAZOS[$prioridad]);

        $p = Pqrs::create($datos);

        return response()->json([
            'message' => "Radicado {$p->code} creado.",
            'id' => $p->id,
            'code' => $p->code,
        ], 201);
    }

    /** Quién del equipo puede quedar a cargo: la lista completa de áreas solo la ve Tecnología. */
    public function responsables(): JsonResponse
    {
        return response()->json(
            DB::table('users as u')
                ->whereRaw(RolesDelUsuario::sqlDelRol('u.id').' = 4')
                ->whereNotNull('u.area_id')->where('u.status', 1)
                ->orderBy('u.name')
                ->get(['u.id', 'u.name'])
        );
    }

    public function updatePqrs(ActualizarPqrsRequest $request, $id)
    {
        $p = Pqrs::findOr($id, fn () => abort(404, 'El PQRS no existe.'));

        $datos = $request->validated();

        $nuevoEstado = (int) ($datos['state'] ?? $p->state);
        $resolucion = $datos['resolution'] ?? $p->resolution;

        // Resolver sin decir cómo deja al cliente sin respuesta y al caso sin
        // historia: es lo que se necesita cuando vuelve a reclamar.
        if ($nuevoEstado >= Pqrs::RESUELTO && trim((string) $resolucion) === '') {
            return response()->json([
                'message' => 'Para resolver o cerrar un PQRS hay que escribir la respuesta.',
            ], 422);
        }

        // Darle responsable a un caso nuevo es empezar a atenderlo: no hace falta otro clic.
        if (! array_key_exists('state', $datos) && $p->state === Pqrs::ABIERTO && ($datos['assigned_to'] ?? null) !== null) {
            $datos['state'] = Pqrs::EN_GESTION;
        }

        if ($nuevoEstado >= Pqrs::RESUELTO && $p->state < Pqrs::RESUELTO) {
            $datos['resolved_at'] = now();
        }

        $p->forceFill($datos)->save();

        return response()->json(['message' => 'PQRS actualizado.']);
    }

    public function addPqrsNote(AnotarEnPqrsRequest $request, $id)
    {
        $p = Pqrs::findOr($id, fn () => abort(404, 'El PQRS no existe.'));

        $datos = $request->validated();

        DB::transaction(function () use ($p, $id, $datos, $request) {
            PqrsNote::create([
                'pqrs_id' => $id,
                'user_id' => $request->user()?->user_id,
                'note' => $datos['note'],
                'is_internal' => $datos['is_internal'] ?? false,
            ]);

            // El primer seguimiento de un caso nuevo ya es gestión: pasa solo a «En gestión».
            if ($p->state === Pqrs::ABIERTO) {
                $p->forceFill(['state' => Pqrs::EN_GESTION])->save();
            }
        });

        return response()->json(['message' => 'Seguimiento agregado.'], 201);
    }

    /* ==================================================================
       SOLICITUDES DE LA WEB PÚBLICA
       Lo que mandan los formularios de la landing: comercios y domiciliarios
       que quieren entrar, conjuntos que piden que los den de alta, barrios que
       piden cobertura y personas que piden que les borren la cuenta.

       No se pueden crear desde el panel a propósito: nacen en el formulario
       público, y una fila escrita a mano acá no tendría autorización de
       tratamiento de datos detrás.
       ================================================================== */
}
