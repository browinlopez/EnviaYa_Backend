<?php

declare(strict_types=1);

namespace App\Services\Reportes;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

// Clientes por mes de su primera compra entregada y cuántos volvieron a comprar después.
class CohortesDeClientes
{
    public const MESES = 6;

    public const SEGUIMIENTO = 3;

    public function calcular(): array
    {
        $hoy = Carbon::now('America/Bogota')->startOfMonth();

        // Un cliente por mes en que compró: con eso alcanza, y no depende del tamaño de cada pedido.
        $compras = DB::select("
            select distinct buyer_id, to_char(date_trunc('month', completed_at), 'YYYY-MM-DD') as mes
            from sales
            where status = 'completed' and channel <> 'pos' and buyer_id is not null and completed_at is not null");

        return self::armar(array_map(fn ($c) => [(int) $c->buyer_id, $c->mes], $compras), $hoy);
    }

    /** @param  list<array{0:int,1:string}>  $compras  pares (cliente, primer día del mes en que compró) */
    public static function armar(array $compras, Carbon $hoy): array
    {
        $meses = [];
        foreach ($compras as [$cliente, $mes]) {
            $meses[$cliente][$mes] = true;
        }

        $porCohorte = [];
        foreach ($meses as $suyos) {
            $primero = min(array_keys($suyos));
            $porCohorte[$primero][] = $suyos;
        }

        $desde = $hoy->copy()->startOfMonth()->subMonths(self::MESES - 1);
        $cohortes = [];
        for ($i = 0; $i < self::MESES; $i++) {
            $mes = $desde->copy()->addMonths($i);
            $grupo = $porCohorte[$mes->toDateString()] ?? [];
            $clientes = count($grupo);

            $vuelven = [];
            for ($k = 1; $k <= self::SEGUIMIENTO; $k++) {
                $despues = $mes->copy()->addMonths($k);
                // Un mes que todavía no llega no es 0 %: no se sabe aún.
                if ($clientes === 0 || $despues->greaterThan($hoy)) {
                    $vuelven[] = null;

                    continue;
                }
                $volvieron = count(array_filter($grupo, fn ($suyos) => isset($suyos[$despues->toDateString()])));
                $vuelven[] = round($volvieron / $clientes * 100, 1);
            }

            $cohortes[] = ['mes' => $mes->toDateString(), 'clientes' => $clientes, 'vuelven' => $vuelven];
        }

        return ['seguimiento' => self::SEGUIMIENTO, 'cohortes' => $cohortes];
    }
}
