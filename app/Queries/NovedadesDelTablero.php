<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\OrdersSales;
use App\Services\DesempenoDeDomiciliarios;
use App\Services\NovedadesDeEntrega;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Quién soltó o trae de vuelta cada pedido y por qué: antes solo lo decía un aviso que se pierde.
final class NovedadesDelTablero
{
    /**
     * @param  Collection<int, OrdersSales>  $pedidos
     * @return array<int, array{tipo: string, quien: ?string, motivo: string, nota: ?string, cuando: string}>
     */
    public static function de(Collection $pedidos): array
    {
        $vuelven = $pedidos->where('state', OrdersSales::DEVOLVIENDO)->pluck('id')->map(fn ($id) => (int) $id)->all();
        // Soltado y sin otro domiciliario todavía: con uno nuevo, lo de antes ya no le sirve al tendero.
        $soltados = $pedidos->filter(fn ($p) => $p->state === OrdersSales::PREPARANDO && $p->domiciliary === null)
            ->pluck('id')->map(fn ($id) => (int) $id)->all();

        return self::devolviendo($vuelven) + self::soltados($soltados);
    }

    /** @param list<int> $ids */
    private static function devolviendo(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('delivery_issues as i')
            ->leftJoin('couriers as c', 'c.id', '=', 'i.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('i.sale_id', $ids)->whereNull('i.return_received_at')
            ->orderBy('i.sale_id')->orderByDesc('i.id')
            ->selectRaw('DISTINCT ON (i.sale_id) i.sale_id, u.name, i.reason, i.note, i.created_at')
            ->get()
            ->mapWithKeys(fn ($f) => [(int) $f->sale_id => [
                'tipo' => 'devolviendo',
                'quien' => $f->name,
                'motivo' => NovedadesDeEntrega::MOTIVOS[$f->reason] ?? 'Otra cosa',
                'nota' => $f->note,
                'cuando' => (string) $f->created_at,
            ]])
            ->all();
    }

    /** @param list<int> $ids */
    private static function soltados(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $prefijo = DesempenoDeDomiciliarios::PREFIJO_SOLTADO;

        return DB::table('delivery_assignments as a')
            ->join('delivery_events as e', 'e.delivery_assignment_id', '=', 'a.id')
            ->leftJoin('couriers as c', 'c.id', '=', 'a.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'c.user_id')
            ->whereIn('a.sale_id', $ids)
            ->where('e.event_type', AsignacionDeEntrega::DEVUELTO)
            ->where('e.notes', 'like', $prefijo.'%')
            ->orderBy('a.sale_id')->orderByDesc('e.id')
            ->selectRaw('DISTINCT ON (a.sale_id) a.sale_id, u.name, e.notes, e.created_at')
            ->get()
            ->mapWithKeys(function ($f) use ($prefijo) {
                // La nota guardada es «Soltado: motivo — nota»: se separa para mostrar cada parte.
                $texto = trim(mb_substr((string) $f->notes, mb_strlen($prefijo)));
                [$motivo, $nota] = array_pad(explode(' — ', $texto, 2), 2, null);

                return [(int) $f->sale_id => [
                    'tipo' => 'soltado',
                    'quien' => $f->name,
                    'motivo' => $motivo !== '' ? $motivo : 'Otra cosa',
                    'nota' => $nota,
                    'cuando' => (string) $f->created_at,
                ]];
            })
            ->all();
    }
}
