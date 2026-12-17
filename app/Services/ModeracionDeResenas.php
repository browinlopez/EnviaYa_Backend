<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Reviews\BusinessReview;
use App\Models\Reviews\DomiciliaryReview;
use App\Queries\ResenasDelPanel;
use Illuminate\Support\Facades\DB;

// Ocultar en vez de borrar: se deshace, deja quién y por qué, y la nota se recalcula igual.
final class ModeracionDeResenas
{
    /** Las reseñas de usuarios no tienen columnas de moderación ni nota que recalcular. */
    public const AMBITOS = ['business', 'domiciliary'];

    /**
     * @param  list<int>  $ids
     * @return array{aplicados: list<int>, fallidos: list<array{id: int, motivo: string}>}
     */
    public function ocultar(string $scope, array $ids, int $quien, string $motivo): array
    {
        return $this->aplicar($scope, $ids, ocultar: true, cambios: [
            'hidden_at' => now(),
            'hidden_by' => $quien,
            'hidden_reason' => $motivo,
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @return array{aplicados: list<int>, fallidos: list<array{id: int, motivo: string}>}
     */
    public function restaurar(string $scope, array $ids): array
    {
        return $this->aplicar($scope, $ids, ocultar: false, cambios: [
            'hidden_at' => null,
            'hidden_by' => null,
            'hidden_reason' => null,
        ]);
    }

    /**
     * @param  list<int>  $ids
     * @param  array<string, mixed>  $cambios
     * @return array{aplicados: list<int>, fallidos: list<array{id: int, motivo: string}>}
     */
    private function aplicar(string $scope, array $ids, bool $ocultar, array $cambios): array
    {
        $m = (new ResenasDelPanel)->mapa($scope);
        $ids = array_values(array_unique($ids));

        return DB::transaction(function () use ($m, $scope, $ids, $ocultar, $cambios) {
            $filas = DB::table($m['table'])->whereIn('id', $ids)->lockForUpdate()
                ->get(['id', 'hidden_at', $m['target_key'].' as destino'])->keyBy('id');

            $aplicados = [];
            $fallidos = [];
            foreach ($ids as $id) {
                $fila = $filas->get($id);
                $motivo = match (true) {
                    $fila === null => 'La reseña no existe.',
                    $ocultar && $fila->hidden_at !== null => 'Ya estaba oculta.',
                    ! $ocultar && $fila->hidden_at === null => 'No estaba oculta.',
                    default => null,
                };
                if ($motivo === null) {
                    $aplicados[] = $id;
                } else {
                    $fallidos[] = ['id' => $id, 'motivo' => $motivo];
                }
            }

            if ($aplicados !== []) {
                DB::table($m['table'])->whereIn('id', $aplicados)->update($cambios + ['updated_at' => now()]);

                $destinos = $filas->only($aplicados)->pluck('destino')->filter()->unique();
                foreach ($destinos as $destino) {
                    $scope === 'business'
                        ? BusinessReview::recalcularPromedio((int) $destino)
                        : DomiciliaryReview::recalcularPromedio((int) $destino);
                }
            }

            return ['aplicados' => $aplicados, 'fallidos' => $fallidos];
        });
    }
}
