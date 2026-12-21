<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Quien compró en la app y lleva N días sin volver; el mostrador no cuenta: no hay a quién avisar.
class ClientesInactivos
{
    public const DIAS = [15, 30, 60, 90];

    // Un cupón cada 30 días como mucho: más seguido deja de ser un detalle y se vuelve ruido.
    public const ESPERA_ENTRE_ENVIOS = 30;

    public function consulta(int $dias): Builder
    {
        $ahora = Carbon::now();
        $corte = $ahora->copy()->subDays($dias);

        $compras = DB::table('sales as s')
            ->join('buyers as b', 'b.id', '=', 's.buyer_id')
            ->join('users as u', 'u.id', '=', 'b.user_id')
            ->where('s.status', 'completed')->where('s.channel', '<>', 'pos')->whereNotNull('s.completed_at')
            ->where('u.status', 1)->whereNull('u.deleted_at')
            ->groupBy('u.id', 'u.name', 'u.phone')
            ->havingRaw('max(s.completed_at) < ?', [$corte])
            ->selectRaw('u.id as user_id, u.name, u.phone, max(s.completed_at) as ultima_compra, count(*) as pedidos, sum(s.total) as total');

        return DB::query()->fromSub($compras, 't')
            ->select('t.*')
            ->selectRaw('floor(extract(epoch from (?::timestamptz - t.ultima_compra)) / 86400)::int as dias_sin_comprar', [$ahora])
            ->selectSub(fn ($q) => $q->from('sales as s2')
                ->join('buyers as b2', 'b2.id', '=', 's2.buyer_id')
                ->join('businesses as n', 'n.id', '=', 's2.business_id')
                ->whereColumn('b2.user_id', 't.user_id')->where('s2.status', 'completed')
                ->groupBy('n.id', 'n.name')->orderByRaw('count(*) desc')->limit(1)->select('n.name'), 'tienda_habitual')
            ->selectSub(fn ($q) => $q->from('winback_sends as w')->whereColumn('w.user_id', 't.user_id')->selectRaw('max(w.sent_at)'), 'ultimo_cupon');
    }

    /** @return array{enviados: int, volvieron: int, tasa: float} de los cupones mandados en los últimos 90 días */
    public function resultados(): array
    {
        $fila = DB::table('winback_sends as w')->where('w.sent_at', '>=', now()->subDays(90))
            ->selectRaw('count(*) as enviados')
            ->selectRaw("count(*) filter (where exists (
                select 1 from sales s join buyers b on b.id = s.buyer_id
                where b.user_id = w.user_id and s.status = 'completed' and s.completed_at > w.sent_at
                  and s.completed_at <= w.sent_at + interval '30 days')) as volvieron")
            ->first();

        return [
            'enviados' => (int) $fila->enviados,
            'volvieron' => (int) $fila->volvieron,
            'tasa' => ProspectosDelPanel::porcentaje((int) $fila->volvieron, (int) $fila->enviados),
        ];
    }
}
