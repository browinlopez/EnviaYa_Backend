<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexUnitMembership;
use Illuminate\Support\Facades\DB;

// Sigue a la dirección principal: guardar la casa de otro no lo vuelve residente (ADR-008 §1).
class ResidenciaDelVecino
{
    public function sincronizar(int $userId): void
    {
        $unidades = DB::table('user_addresses')
            ->where('user_id', $userId)
            ->where('status', 1)
            ->where('is_primary', true)
            ->whereNotNull('complex_unit_id')
            ->distinct()
            ->pluck('complex_unit_id')
            ->map(fn ($id) => (int) $id);

        // Uno por uno y con su modelo: cada apertura y cada cierre quedan en la auditoría.
        ComplexUnitMembership::where('user_id', $userId)
            ->whereNull('ended_at')
            ->whereNotIn('complex_unit_id', $unidades->all() ?: [0])
            ->get()
            ->each(fn (ComplexUnitMembership $m) => $m->update(['ended_at' => now()]));

        $abiertas = ComplexUnitMembership::where('user_id', $userId)->whereNull('ended_at')
            ->pluck('complex_unit_id')->map(fn ($id) => (int) $id);

        foreach ($unidades->diff($abiertas) as $unidad) {
            ComplexUnitMembership::create([
                'complex_unit_id' => $unidad,
                'user_id' => $userId,
                'role' => ComplexUnitMembership::RESIDENTE,
                'started_at' => now(),
                'confirmation_status' => ComplexUnitMembership::PENDIENTE,
            ]);
        }

        DB::table('buyers')->where('user_id', $userId)->update(['is_complex_resident' => $unidades->isNotEmpty()]);
    }
}
