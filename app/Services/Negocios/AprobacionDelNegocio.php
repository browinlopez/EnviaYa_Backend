<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Business;
use Illuminate\Support\Facades\DB;

// Cada método devuelve null si se aplicó o el motivo por el que no: el lote los junta sin abortar.
final class AprobacionDelNegocio
{
    public const NO_EXISTE = 'El negocio no existe.';

    public function aprobar(int $id, int $quien): ?string
    {
        $negocio = Business::query()->lockForUpdate()->find($id);

        if (! $negocio) {
            return self::NO_EXISTE;
        }

        if ($negocio->approval_status === Business::APROBADO) {
            return 'Ya estaba aprobado.';
        }

        // Aprobar es publicarlo: sin encenderlo, la aprobación no se notaría en la app.
        $negocio->forceFill([
            'approval_status' => Business::APROBADO,
            'approval_reviewed_by' => $quien,
            'approval_reviewed_at' => now(),
            'approval_rejection_reason' => null,
        ]);
        $negocio->is_active = true;
        $negocio->save();

        return null;
    }

    public function rechazar(int $id, int $quien, string $motivo): ?string
    {
        $negocio = Business::query()->lockForUpdate()->find($id);

        if (! $negocio) {
            return self::NO_EXISTE;
        }

        // Un aprobado ya está en la app: sacarlo es «Desactivar», que no necesita motivo de revisión.
        if ($negocio->approval_status !== Business::PENDIENTE) {
            return 'Solo se rechaza un negocio pendiente de aprobación.';
        }

        $negocio->forceFill([
            'approval_status' => Business::RECHAZADO,
            'approval_reviewed_by' => $quien,
            'approval_reviewed_at' => now(),
            'approval_rejection_reason' => $motivo,
        ]);
        $negocio->is_active = false;
        $negocio->save();

        return null;
    }

    /**
     * @param  list<int>  $ids
     * @return array{aplicados: list<int>, fallidos: list<array{id: int, motivo: string}>}
     */
    public function aprobarVarios(array $ids, int $quien): array
    {
        return DB::transaction(function () use ($ids, $quien) {
            $aplicados = [];
            $fallidos = [];

            foreach (array_values(array_unique($ids)) as $id) {
                $motivo = $this->aprobar($id, $quien);
                if ($motivo === null) {
                    $aplicados[] = $id;
                } else {
                    $fallidos[] = ['id' => $id, 'motivo' => $motivo];
                }
            }

            return ['aplicados' => $aplicados, 'fallidos' => $fallidos];
        });
    }
}
