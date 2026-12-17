<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Un fallo agrupado se cierra entero; si vuelve a pasar, la fila nueva nace abierta y reaparece.
final class AtencionDeFallos
{
    public const ESTADOS = ['abierto', 'resuelto', 'ignorado'];

    /**
     * @param  list<int>|null  $ids  uno por uno; si es null se usa el grupo mensaje + pantalla
     * @return int cuántas filas cambiaron
     */
    public function marcar(string $estado, ?string $nota, int $quien, ?array $ids, ?string $mensaje, ?string $pantalla): int
    {
        return DB::transaction(function () use ($estado, $nota, $quien, $ids, $mensaje, $pantalla) {
            $q = DB::table('client_errors')->where('status', '<>', $estado);

            if ($ids !== null) {
                $q->whereIn('id', $ids);
            } else {
                $this->delGrupo($q, (string) $mensaje, $pantalla);
            }

            $abrir = $estado === 'abierto';

            return $q->update([
                'status' => $estado,
                'status_note' => $abrir ? null : $nota,
                'status_by' => $abrir ? null : $quien,
                'status_at' => $abrir ? null : now(),
            ]);
        });
    }

    // La pantalla puede ser nula (la app reventó antes de saber dónde estaba) y `= NULL` no casa nada.
    private function delGrupo(Builder $q, string $mensaje, ?string $pantalla): void
    {
        $q->where('message', $mensaje);
        $pantalla === null || $pantalla === '' ? $q->whereNull('screen') : $q->where('screen', $pantalla);
    }
}
