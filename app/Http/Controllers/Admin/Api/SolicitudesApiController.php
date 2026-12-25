<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ActualizarSolicitudRequest;
use App\Http\Requests\Admin\EliminarCuentaDeSolicitudRequest;
use App\Http\Requests\Admin\FiltrarSolicitudesRequest;
use App\Models\Operacion\LandingRequest;
use App\Models\Operacion\Pqrs;
use App\Models\User;
use App\Queries\HistorialDelRegistro;
use App\Services\Identidad\BajaDeLaCuenta;
use App\Support\FiltroDeFechas;
use App\Support\RangoDeFechas;
use App\Support\SolicitudesPorArea;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class SolicitudesApiController extends Controller
{
    public function solicitudes(FiltrarSolicitudesRequest $request)
    {
        $area = $request->user()?->area;
        // Cada área ve solo los tipos que atiende; las cifras de arriba también.
        $suyas = fn () => SolicitudesPorArea::filtrar(LandingRequest::query(), $area);

        $q = $suyas()
            ->leftJoin('users as a', 'a.id', '=', 'landing_requests.assigned_to')
            ->orderByDesc('landing_requests.id');

        if ($request->filled('state')) {
            $q->where('landing_requests.status', (int) $request->query('state'));
        }

        if ($request->filled('type')) {
            $q->where('landing_requests.type', LandingRequest::enIngles((string) $request->query('type')));
        }

        // Lista y recibidas van por fecha; nuevas, en gestión y vencidas cuentan todo lo pendiente.
        $rango = RangoDeFechas::delPanel($request);
        RangoDeFechas::recortar($q, $rango, 'landing_requests.created_at');
        $del = fn () => RangoDeFechas::recortar($suyas(), $rango, 'created_at');

        $filas = $q->get([
            'landing_requests.*',
            'a.name as assignee_name',
        ]);

        return response()->json([
            // Cada fila ya es un modelo, así que el vencimiento lo contesta
            // ella misma: en PQRS hace falta rearmarlo porque aquella consulta
            // devuelve objetos planos.
            'data' => $filas->each(fn ($s) => $s->overdue = $s->vencida()),
            'summary' => [
                'nuevas' => $suyas()->where('status', LandingRequest::NUEVA)->count(),
                'en_gestion' => $suyas()->where('status', LandingRequest::EN_GESTION)->count(),
                /*
                 * Vencidas son, hoy por hoy, solo eliminaciones de cuenta: son
                 * las únicas con plazo comprometido. Que aparezcan aparte no es
                 * un adorno: pasarse de los quince días hábiles prometidos en
                 * /eliminar-cuenta es un incumplimiento público, no un retraso
                 * interno.
                 */
                'vencidas' => $suyas()->whereIn('status', [LandingRequest::NUEVA, LandingRequest::EN_GESTION])
                    ->whereNotNull('due_at')
                    ->where('due_at', '<', now())
                    ->count(),
                // Con fechas elegidas son las del periodo; sin fechas, las del mes en curso.
                'mes' => ($rango ? $del() : FiltroDeFechas::elMes(
                    $suyas(),
                    'created_at', (int) now()->year, (int) now()->month,
                ))->count(),
                // Cuántas hay de cada tipo, para el tablero del panel.
                'por_tipo' => $del()->selectRaw('type, count(*) as total')
                    ->groupBy('type')
                    ->get()
                    ->mapWithKeys(fn ($f) => [$f->type => (int) $f->getAttributes()['total']]),
            ],
            // Para que el panel ofrezca en el filtro solo los tipos de esta área.
            'tipos' => SolicitudesPorArea::tiposDe($area) ?? LandingRequest::TIPOS,
        ]);
    }

    public function showSolicitud($id)
    {
        $s = LandingRequest::with('assignee:id,name')
            ->findOr($id, fn () => abort(404, 'La solicitud no existe.'));
        $this->exigirQueLeToque($s);

        return response()->json($s);
    }

    /** Quién la tomó, la movió o la cerró: una eliminación de cuenta tiene que poder demostrarse. */
    public function historialSolicitud(int $id): JsonResponse
    {
        $s = LandingRequest::findOr($id, fn () => abort(404, 'La solicitud no existe.'));
        $this->exigirQueLeToque($s);

        return response()->json(HistorialDelRegistro::sePuedeLeer()
            ? ['data' => HistorialDelRegistro::de(LandingRequest::class, $id)]
            : ['data' => [], 'unavailable' => true]);
    }

    /**
     * La foto o el comprobante de una PQRS.
     *
     * Vive en el disco privado y solo sale por acá, con sesión y con permiso
     * del módulo: nunca tiene una URL pública que se pueda reenviar.
     */
    public function adjuntoSolicitud($id)
    {
        $s = LandingRequest::findOr($id, fn () => abort(404, 'La solicitud no existe.'));
        $this->exigirQueLeToque($s);

        $disco = Storage::disk(LandingRequest::ADJUNTO_DISCO);

        if (! $s->attachment_path || ! $disco->exists($s->attachment_path)) {
            abort(404, 'Esta solicitud no trae adjunto.');
        }

        return $disco->download(
            $s->attachment_path,
            $s->attachment_name ?: basename($s->attachment_path),
        );
    }

    public function updateSolicitud(ActualizarSolicitudRequest $request, $id)
    {
        $s = LandingRequest::findOr($id, fn () => abort(404, 'La solicitud no existe.'));
        $this->exigirQueLeToque($s);

        $datos = $request->validated();

        $nuevoEstado = (int) ($datos['state'] ?? $s->state);
        $resolucion = $datos['resolution'] ?? $s->resolution;

        /*
         * Descartar sin decir por qué deja a la siguiente persona sin saber si
         * ya se habló con ese tendero o si nadie lo miró. En una eliminación
         * de cuenta es además la constancia de qué se hizo con la petición.
         */
        if ($nuevoEstado === LandingRequest::DESCARTADA && trim((string) $resolucion) === '') {
            return response()->json([
                'message' => 'Para descartar una solicitud hay que escribir el motivo.',
            ], 422);
        }

        if ($nuevoEstado >= LandingRequest::ATENDIDA && $s->state < LandingRequest::ATENDIDA) {
            $datos['handled_at'] = now();
        }

        $s->forceFill($datos)->save();

        return response()->json(['message' => 'Solicitud actualizada.']);
    }

    // El plazo legal es de quince días: antes solo se cumplía por consola con `cuenta:eliminar`.
    public function eliminarCuenta(EliminarCuentaDeSolicitudRequest $request, BajaDeLaCuenta $baja, $id)
    {
        $s = LandingRequest::findOr($id, fn () => abort(404, 'La solicitud no existe.'));

        if ($s->type !== 'eliminacion') {
            return response()->json(['message' => 'Esta solicitud no pide eliminar una cuenta.'], 422);
        }
        $this->exigirQueLeToque($s);
        if ($s->state >= LandingRequest::ATENDIDA) {
            return response()->json(['message' => 'Esta solicitud ya se cerró.'], 422);
        }

        $datos = $request->validated();
        $usuario = $this->cuentaDeLaSolicitud($s, $datos['user_id'] ?? null);

        if ($motivo = $baja->impedimento($usuario)) {
            return response()->json(['message' => $motivo], 422);
        }

        /** @var User $usuario */
        $cuenta = (int) $usuario->getKey();
        $baja->anonimizar($usuario);

        $nota = trim((string) ($datos['resolution'] ?? ''));
        $s->forceFill([
            'state' => LandingRequest::ATENDIDA,
            'handled_at' => now(),
            'resolution' => $nota !== '' ? "Cuenta eliminada. {$nota}" : 'Cuenta eliminada.',
        ])->save();

        // Solo ids: el rastro no puede guardar el nombre ni el correo que se acaban de borrar.
        Log::channel('audit')->info('cuenta-eliminada', [
            'user_id' => $request->user()?->getKey(),
            'cuenta' => $cuenta,
            'solicitud' => $s->code,
        ]);

        return response()->json([
            'message' => 'Cuenta eliminada. Falta confirmárselo por escrito a la persona.',
            'user_id' => $cuenta,
        ]);
    }

    // La web no sabe quién es en la app: se busca por el correo que dejó, salvo que se señale otra.
    private function cuentaDeLaSolicitud(LandingRequest $s, mixed $elegida): ?User
    {
        if ($elegida) {
            return User::find((int) $elegida);
        }

        $correo = $s->contact_email
            ?: (filter_var($s->contact, FILTER_VALIDATE_EMAIL) ? $s->contact : null);

        if (! $correo) {
            return null;
        }

        return User::whereRaw('lower(email) = ?', [mb_strtolower(trim((string) $correo))])->first();
    }

    // Abrir o atender una solicitud de otro tipo se niega igual que la lista la esconde.
    private function exigirQueLeToque(LandingRequest $s): void
    {
        abort_unless(
            SolicitudesPorArea::leToca(request()->user()?->area, $s),
            403,
            'Esta solicitud la atiende otra área.',
        );
    }

    /* ==================================================================
       CONTABILIDAD · LIQUIDACIONES
       ================================================================== */
}
