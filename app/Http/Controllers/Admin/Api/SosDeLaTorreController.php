<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Events\SosLanzado;
use App\Http\Controllers\Controller;
use App\Models\Operacion\SafetyIncident;
use App\Queries\SosDeLaTorre;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

// Los SOS en la Torre: «Atendido» cambia su estado y deja quién y cuándo; nunca se borra.
class SosDeLaTorreController extends Controller
{
    public function index(SosDeLaTorre $sos): JsonResponse
    {
        return response()->json(['data' => $sos->abiertos()]);
    }

    public function atender(Request $request, $id, SosDeLaTorre $sos): JsonResponse
    {
        $incidente = SafetyIncident::where('is_sos', true)->find((int) $id);
        abort_if(! $incidente, 404, 'Ese SOS no existe.');

        if ($incidente->attended_at !== null) {
            return response()->json(['message' => 'Ese SOS ya estaba atendido.', 'sos' => $sos->fila((int) $id)]);
        }

        // Pasa a «en investigación»: SST lo cierra después con las acciones, como cualquier incidente.
        $incidente->forceFill([
            'attended_at' => now(),
            'attended_by' => (int) $request->user()?->user_id ?: null,
            'state' => $incidente->state === SafetyIncident::ABIERTO ? SafetyIncident::EN_INVESTIGACION : $incidente->state,
        ])->save();

        try {
            broadcast(SosLanzado::de($incidente));
        } catch (\Throwable $e) {
            Log::warning('No se pudo anunciar el SOS atendido', ['id' => $incidente->id, 'error' => $e->getMessage()]);
        }

        return response()->json(['message' => 'SOS marcado como atendido.', 'sos' => $sos->fila((int) $id)]);
    }
}
