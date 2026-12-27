<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Models\Buyer\ResidentialComplex;
use App\Models\Operacion\PqrsNote;
use App\Support\RastroEnAuditoria;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** El cambio de torres que pide un conjunto en Aliados: se ve en su PQRS y se aplica desde ahí. */
class CambiosDeFormaApiController extends Controller
{
    // La solicitud atada al PQRS, o null si el caso no es un cambio de torres.
    public function delPqrs(int $id): JsonResponse
    {
        $fila = DB::table('complex_change_requests as r')
            ->join('residential_complexes as c', 'c.id', '=', 'r.complex_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.applied_by')
            ->where('r.support_request_id', $id)
            ->orderByDesc('r.id')
            ->first([
                'r.id', 'r.complex_id', 'c.name as complex_name', 'r.towers_before', 'r.apartments_before',
                'r.towers_count', 'r.apartments_per_tower', 'c.towers_count as towers_now',
                'c.apartments_per_tower as apartments_now', 'r.note', 'r.applied_at', 'u.name as applied_by_name',
            ]);

        return response()->json(['data' => $fila ? $this->forma($fila) : null]);
    }

    public function aplicar(Request $request, int $id): JsonResponse
    {
        $solicitud = DB::table('complex_change_requests')->where('id', $id)->first();
        abort_if($solicitud === null, 404, 'La solicitud no existe.');

        if ($solicitud->applied_at !== null) {
            return response()->json(['message' => 'Este cambio ya se aplicó.', 'code' => 'ya_aplicado'], 409);
        }

        $quien = $request->user();

        DB::transaction(function () use ($solicitud, $quien) {
            $conjunto = DB::table('residential_complexes')->where('id', $solicitud->complex_id)->lockForUpdate()
                ->first(['towers_count', 'apartments_per_tower']);
            abort_if($conjunto === null, 404, 'El conjunto ya no existe.');

            $antes = ['towers_count' => $conjunto->towers_count, 'apartments_per_tower' => $conjunto->apartments_per_tower];
            $despues = ['towers_count' => (int) $solicitud->towers_count, 'apartments_per_tower' => (int) $solicitud->apartments_per_tower];

            DB::table('residential_complexes')->where('id', $solicitud->complex_id)->update($despues + ['updated_at' => now()]);
            DB::table('complex_change_requests')->where('id', $solicitud->id)
                ->update(['applied_at' => now(), 'applied_by' => $quien?->user_id, 'updated_at' => now()]);

            RastroEnAuditoria::anotar(ResidentialComplex::class, (int) $solicitud->complex_id, 'cambio_de_forma', $antes, $despues);

            if ($solicitud->support_request_id !== null) {
                PqrsNote::create([
                    'pqrs_id' => $solicitud->support_request_id,
                    'user_id' => $quien?->user_id,
                    'note' => "Cambio aplicado al conjunto: {$despues['towers_count']} torres × "
                        ."{$despues['apartments_per_tower']} apartamentos por torre.",
                    'is_internal' => true,
                ]);
            }
        });

        return response()->json(['message' => 'Cambio aplicado al conjunto.']);
    }

    /** @return array<string, mixed> */
    private function forma(object $f): array
    {
        $entero = fn ($v) => $v === null ? null : (int) $v;

        return [
            'id' => (int) $f->id,
            'complex_id' => (int) $f->complex_id,
            'complex_name' => $f->complex_name,
            'antes' => ['torres' => $entero($f->towers_before), 'apartamentos' => $entero($f->apartments_before)],
            'pide' => ['torres' => (int) $f->towers_count, 'apartamentos' => (int) $f->apartments_per_tower],
            'hoy' => ['torres' => $entero($f->towers_now), 'apartamentos' => $entero($f->apartments_now)],
            'note' => $f->note,
            'applied_at' => $f->applied_at,
            'applied_by_name' => $f->applied_by_name,
        ];
    }
}
