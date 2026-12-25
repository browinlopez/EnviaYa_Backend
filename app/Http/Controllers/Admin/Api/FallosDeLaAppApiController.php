<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MarcarFallosRequest;
use App\Services\AtencionDeFallos;
use App\Support\ListadoPaginado;
use App\Support\PeriodoDelListado;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * LO QUE SE ROMPIÓ EN EL TELÉFONO DE ALGUIEN.
 *
 * La app manda aquí toda excepción que tumba una pantalla (`ErrorBoundary` →
 * `POST /v1/app/errores`). Antes no había NADA: ni Sentry, ni Crashlytics, ni
 * registro propio, y lo único que se veía de un fallo era una desinstalación.
 *
 * Guardarlo servía de poco sin dónde mirarlo: la tabla existía y solo se podía
 * consultar entrando al contenedor. Esta es esa pantalla.
 *
 * LO QUE DE VERDAD SE PREGUNTA no es «qué fallos hubo» sino «QUÉ SE ESTÁ
 * ROMPIENDO», que es otra cosa: el mismo fallo en cien teléfonos es UN
 * problema, no cien. Por eso el resumen agrupa por mensaje y pantalla, y ordena
 * por cuánta gente lo sufrió.
 */
class FallosDeLaAppApiController extends Controller
{
    /** El listado, uno por uno, para mirar un caso concreto. */
    public function fallos(Request $request)
    {
        $q = DB::table('client_errors as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('users as su', 'su.id', '=', 'e.status_by')
            ->select([
                'e.id', 'e.platform', 'e.app_version', 'e.screen as pantalla',
                'e.message as mensaje', 'e.stack_trace as traza', 'e.created_at',
                'u.name as user_name', 'u.email as user_email',
                'e.status as estado', 'e.status_note as nota', 'e.status_at as estado_at',
                'su.name as estado_por',
            ]);

        if ($estado = $this->estado($request)) {
            $q->where('e.status', $estado);
        }

        if ($plataforma = trim((string) $request->query('platform', ''))) {
            $q->where('e.platform', $plataforma);
        }

        if ($version = trim((string) $request->query('app_version', ''))) {
            $q->where('e.app_version', $version);
        }

        if ($dias = (int) $request->query('days')) {
            $q->where('e.created_at', '>=', Carbon::now()->subDays($dias));
        }

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['e.message', 'e.screen', 'u.name', 'u.email'],
            ordenables: [
                'id' => 'e.id',
                'created_at' => 'e.created_at',
                'pantalla' => 'e.screen',
                'app_version' => 'e.app_version',
            ],
            ordenPorDefecto: 'created_at',
            columnaDelPeriodo: 'e.created_at',
        ));
    }

    /**
     * El resumen: qué se está rompiendo, agrupado.
     *
     * `personas` y no solo `veces`: veinte fallos de una misma persona que
     * insiste son un caso; veinte de veinte personas distintas es una avería.
     * La diferencia decide qué se arregla primero.
     */
    public function resumen(Request $request)
    {
        // Con desde/hasta manda el periodo; sin ellos, los últimos días (7 por omisión).
        $periodo = PeriodoDelListado::leer($request);
        $desde = ($periodo['desde'] ?? null)
            ? Carbon::parse($periodo['desde'])->startOfDay()
            : ($periodo ? null : Carbon::now()->subDays((int) $request->query('days', 7)));
        $estado = $this->estado($request);
        $semana = fn () => PeriodoDelListado::aplicar(
            DB::table('client_errors')->when(! $periodo, fn ($q) => $q->where('created_at', '>=', $desde)),
            $periodo, 'created_at',
        );

        // El filtro de estado solo toca los grupos: las cifras de la semana siguen contando todo.
        $filas = $semana()->when($estado, fn ($q) => $q->where('status', $estado))
            ->select([
                'message as mensaje',
                'screen as pantalla',
                DB::raw('COUNT(*) as veces'),
                DB::raw('COUNT(DISTINCT user_id) as personas'),
                DB::raw('MAX(created_at) as ultimo'),
                DB::raw('MIN(created_at) as primero'),
                // Un grupo sin abiertos ya se atendió; si vuelve a pasar, la fila nueva lo reabre.
                DB::raw("SUM(CASE WHEN status = 'abierto' THEN 1 ELSE 0 END) as abiertos"),
                DB::raw('MAX(status_note) as nota'),
            ])
            ->groupBy('message', 'screen')
            ->orderByDesc('veces')
            ->limit(50)
            ->get();

        return response()->json([
            'desde' => $desde?->toIso8601String(),
            'periodo' => $periodo,
            'total' => $semana()->count(),
            'abiertos' => $semana()->where('status', 'abierto')->count(),
            'grupos' => $filas,
            /*
             * Por version, para responder «¿esto lo trajo la ultima entrega?».
             * Es la primera pregunta despues de publicar.
             */
            'por_version' => $semana()
                ->select('app_version', DB::raw('COUNT(*) as veces'))
                ->groupBy('app_version')
                ->orderByDesc('veces')
                ->get(),
        ]);
    }

    public function marcar(MarcarFallosRequest $request, AtencionDeFallos $atencion): JsonResponse
    {
        $d = $request->validated();
        $ids = isset($d['ids']) ? array_values(array_map('intval', $d['ids'])) : null;

        $cambiados = $atencion->marcar(
            $d['estado'], $d['nota'] ?? null, (int) $request->user()->getKey(),
            $ids, $d['mensaje'] ?? null, $d['pantalla'] ?? null,
        );

        return response()->json([
            'message' => $cambiados === 0 ? 'No había nada que cambiar.' : "Se marcaron {$cambiados} fallo(s).",
            'applied' => $cambiados,
        ]);
    }

    // Lista blanca: un estado desconocido no filtra en vez de devolver vacío sin explicación.
    private function estado(Request $request): ?string
    {
        $estado = (string) $request->query('estado', '');

        return in_array($estado, AtencionDeFallos::ESTADOS, true) ? $estado : null;
    }
}
