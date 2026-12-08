<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexUnitMembership;
use Illuminate\Support\Facades\DB;

// La residencia sigue a las direcciones activas: se abre y se cierra con ellas (ADR-008 §1).
class ResidenciaDelVecino
{
    public function sincronizar(int $userId): void
    {
        $unidades = DB::table('user_addresses')
            ->where('user_id', $userId)
            ->where('status', 1)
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
                'confirmation_status' => $this->estadoAlVolver($userId, $unidad),
            ]);
        }
    }

    // Volver al apartamento que el administrador ya confirmó no le pide otra confirmación.
    private function estadoAlVolver(int $userId, int $unidad): string
    {
        $anterior = ComplexUnitMembership::where('user_id', $userId)
            ->where('complex_unit_id', $unidad)
            ->orderByDesc('id')
            ->value('confirmation_status');

        return $anterior === ComplexUnitMembership::CONFIRMADA
            ? ComplexUnitMembership::CONFIRMADA
            : ComplexUnitMembership::PENDIENTE;
    }
}
