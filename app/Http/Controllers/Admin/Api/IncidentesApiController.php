<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FiltrarIncidentesRequest;
use App\Http\Requests\Admin\IncidenteRequest;
use App\Models\Operacion\Pqrs;
use App\Models\Operacion\SafetyIncident;
use App\Support\FiltroDeFechas;
use App\Support\PaginaOpcional;
use App\Support\RangoDeFechas;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class IncidentesApiController extends Controller
{
    public function incidentes(FiltrarIncidentesRequest $request)
    {
        $q = SafetyIncident::query()
            ->leftJoin('couriers as d', 'd.id', '=', 'safety_incidents.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->orderByDesc('safety_incidents.occurred_at')
            ->orderByDesc('safety_incidents.id');

        if ($request->filled('state')) {
            $q->where('safety_incidents.status', (int) $request->query('state'));
        }

        // Por el día en que pasó: lo que reporta la ARL es cuándo ocurrió, no cuándo se anotó.
        $rango = RangoDeFechas::delPanel($request);
        RangoDeFechas::recortar($q, $rango, 'safety_incidents.occurred_at');

        [$filas, $meta] = PaginaOpcional::filas($request, $q->select(['safety_incidents.*', 'u.name as domiciliary_name']));

        $todos = RangoDeFechas::recortar(SafetyIncident::query(), $rango, 'occurred_at');
        // Con fechas elegidas, las cifras del año pasan a ser las del periodo.
        $delAnio = fn ($q) => $rango ? $q : FiltroDeFechas::elAnio($q, 'occurred_at', (int) now()->year);

        return response()->json(PaginaOpcional::conMeta([
            'data' => $filas,
            'summary' => [
                'abiertos' => (clone $todos)->where('status', SafetyIncident::ABIERTO)->count(),
                'investigando' => (clone $todos)->where('status', SafetyIncident::EN_INVESTIGACION)->count(),
                'graves_anio' => $delAnio(
                    (clone $todos)->where('severity', SafetyIncident::GRAVEDADES_V3['grave']),
                )->count(),
                // Días de incapacidad acumulados: es el número que piden la ARL
                // y los indicadores de severidad.
                'dias_incapacidad_anio' => (int) $delAnio(clone $todos)->sum('days_off'),

            ],
        ], $meta));
    }

    public function storeIncidente(IncidenteRequest $request)
    {
        $datos = $request->validated();
        $datos['reported_by'] = $request->user()?->user_id;
        $datos = self::horaDeColombia($datos);

        $i = SafetyIncident::create($datos);

        return response()->json(['message' => 'Incidente registrado.', 'id' => $i->id], 201);
    }

    public function updateIncidente(Request $request, $id)
    {
        $i = SafetyIncident::findOr($id, fn () => abort(404, 'El incidente no existe.'));
        /*
         * EN LINEA Y NO EN UN FormRequest, a proposito: la busqueda de arriba
         * contesta 404 cuando el registro no existe, y eso tiene que ir ANTES
         * que un error de validacion. Las reglas no se repiten: se piden a
         * `IncidenteRequest` en modo parcial.
         */
        $datos = self::horaDeColombia($request->validate(IncidenteRequest::reglas(parcial: true)));

        // Cerrar sin decir qué se hizo deja un registro que solo sirve para
        // contar cuántos hubo, y el módulo existe para que no se repitan.
        $cerrando = (int) ($datos['state'] ?? $i->state) === SafetyIncident::CERRADO;
        $acciones = $datos['actions'] ?? $i->actions;

        if ($cerrando && trim((string) $acciones) === '') {
            return response()->json([
                'message' => 'Para cerrar un incidente hay que registrar qué acciones se tomaron.',
            ], 422);
        }

        if ($cerrando && $i->state !== SafetyIncident::CERRADO) {
            $datos['closed_at'] = now();
        }

        $i->forceFill($datos)->save();

        return response()->json(['message' => 'Incidente actualizado.']);
    }

    // El panel manda UTC (ISO con «Z»): el cast la guardaba como hora de Colombia, 5 h corrida.
    /**
     * @param  array<string, mixed>  $datos
     * @return array<string, mixed>
     */
    private static function horaDeColombia(array $datos): array
    {
        if (! empty($datos['occurred_at'])) {
            // Sin zona se lee como hora de Colombia, que es lo que la persona escribió en el campo.
            $datos['occurred_at'] = Carbon::parse((string) $datos['occurred_at'], 'America/Bogota')
                ->setTimezone(config('app.timezone'));
        }

        return $datos;
    }

    /* ==================================================================
       CALIDAD · PQRS
       ================================================================== */
}
