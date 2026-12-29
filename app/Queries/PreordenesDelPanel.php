<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Chat\LineaDePreorden;
use App\Models\Chat\Preorden;
use App\Models\Chat\PreordenEvento;
use App\Services\PreordenDelChat;
use App\Support\RangoDeFechas;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Las cifras de las preórdenes para el panel, todas sobre la tabla y sus índices.
class PreordenesDelPanel
{
    /**
     * @param  array{0: Carbon, 1: Carbon}|null  $rango  si llega, reemplaza a `$dias`
     * @return array<string, mixed>
     */
    public function resumen(int $dias, ?array $rango = null): array
    {
        $filas = ($rango
            ? RangoDeFechas::recortar(Preorden::with('lineas'), $rango, 'created_at')
            : Preorden::with('lineas')->where('created_at', '>=', now()->subDays($dias)))->get();

        $creadas = $filas->count();
        $pagadas = $filas->filter(fn (Preorden $f) => $f->estado() === PreordenDelChat::PAGADA);
        $ajustadas = $filas->where('is_adjusted', true);
        $cobrado = $this->cobrado($filas);

        return [
            'days' => $dias,
            'periodo' => $rango ? ['desde' => $rango[0]->toDateString(), 'hasta' => $rango[1]->toDateString()] : null,
            'creadas' => $creadas,
            'confirmadas' => $filas->whereNotNull('confirmed_at')->count(),
            'pagadas' => $pagadas->count(),
            'canceladas' => $filas->where('status', 'cancelled')->count(),
            'pendientes' => $filas->filter(fn (Preorden $f) => $f->estado() === PreordenDelChat::PENDIENTE)->count(),
            'ajustadas' => $ajustadas->count(),
            'del_cliente' => $filas->where('origin', 'cliente')->count(),
            'del_negocio' => $filas->where('origin', 'negocio')->count(),
            'conversion' => $creadas > 0 ? round($pagadas->count() / $creadas, 4) : 0,
            'monto_pagado' => round((float) $pagadas->sum(fn (Preorden $f) => $cobrado[$f->id]), 2),
            ...$this->cuantoSeAjusta($ajustadas->mapWithKeys(fn (Preorden $f) => [$f->id => $f->total()])->all()),
            'negocios' => $this->porNegocio($filas, $cobrado),
            'recientes' => $this->recientes($filas),
        ];
    }

    // Lo cobrado es lo pactado menos la promoción que rebajó su venta (ADR-009 hecho 40).
    /**
     * @param  Collection<int, Preorden>  $filas
     * @return array<int, float> preorden => cobrado
     */
    private function cobrado(Collection $filas): array
    {
        $descuentos = DB::table('sales')->whereIn('id', $filas->pluck('sale_id')->filter())->pluck('discount', 'id');

        return $filas->mapWithKeys(fn (Preorden $f) => [
            $f->id => round(max(0.0, $f->total() - (float) ($descuentos[$f->sale_id] ?? 0)), 2),
        ])->all();
    }

    /**
     * @param  array<int, mixed>  $totales  id => total final
     * @return array{ajuste_total: float, ajuste_promedio: float}
     */
    private function cuantoSeAjusta(array $totales): array
    {
        if ($totales === []) {
            return ['ajuste_total' => 0.0, 'ajuste_promedio' => 0.0];
        }

        // Lo que pidió el cliente sale del primer evento; lo que quedó, de la fila.
        $originales = PreordenEvento::whereIn('preorder_id', array_keys($totales))
            ->whereIn('action', ['creada', 'migrada'])
            ->get(['preorder_id', 'after_data'])
            ->mapWithKeys(fn ($e) => [$e->preorder_id => (float) ($e->after_data['total'] ?? 0)]);

        $diferencias = collect($totales)
            ->map(fn ($final, $id) => max(0, ($originales[$id] ?? (float) $final) - (float) $final));

        return [
            'ajuste_total' => round($diferencias->sum(), 2),
            'ajuste_promedio' => round($diferencias->avg() ?? 0, 2),
        ];
    }

    /**
     * @param  Collection<int, Preorden>  $filas
     * @param  array<int, float>  $cobrado
     * @return array<int, array<string, mixed>>
     */
    private function porNegocio($filas, array $cobrado): array
    {
        $nombres = DB::table('businesses')->whereIn('id', $filas->pluck('business_id')->filter())->pluck('name', 'id');

        return $filas->groupBy('business_id')
            ->map(fn ($del, $id) => [
                'busines_id' => (int) $id,
                'nombre' => $nombres[$id] ?? 'Sin negocio',
                'creadas' => $del->count(),
                'pagadas' => $del->where('status', 'confirmed')->count(),
                'canceladas' => $del->where('status', 'cancelled')->count(),
                'ajustadas' => $del->where('is_adjusted', true)->count(),
                'monto_pagado' => round((float) $del->where('status', 'confirmed')->sum(fn (Preorden $f) => $cobrado[$f->id]), 2),
            ])
            ->sortByDesc('creadas')
            ->take(10)
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Preorden>  $filas
     * @return array<int, array<string, mixed>>
     */
    private function recientes($filas): array
    {
        $ultimas = $filas->sortByDesc('id')->take(15);
        $negocios = DB::table('businesses')->whereIn('id', $ultimas->pluck('business_id')->filter())->pluck('name', 'id');
        $clientes = DB::table('users')->whereIn('id', $ultimas->pluck('buyer_user_id')->filter())->pluck('name', 'id');

        return $ultimas->map(fn (Preorden $f) => [
            'id' => $f->id,
            'chat_id' => $f->chat_id,
            'negocio' => $negocios[$f->business_id] ?? 'Sin negocio',
            'cliente' => $clientes[$f->buyer_user_id] ?? 'Sin cliente',
            'de' => $f->origin,
            'status' => $f->estado(),
            'total' => $f->total(),
            'ajustada' => $f->is_adjusted,
            'productos' => $f->lineas->count(),
            'order_id' => $f->sale_id,
            'created_at' => $f->created_at?->toIso8601String(),
        ])->values()->all();
    }

    // Una preorden entera: lo pactado renglón por renglón y su historia de cambios.
    /** @return array<string, mixed>|null */
    public function detalle(int $id): ?array
    {
        $f = Preorden::with(['lineas', 'eventos'])->find($id);

        if (! $f) {
            return null;
        }

        $nombres = DB::table('users')
            ->whereIn('id', collect([$f->buyer_user_id, $f->created_by])->merge($f->eventos->pluck('user_id'))
                ->merge($f->lineas->pluck('weighed_by'))->filter()->unique())
            ->pluck('name', 'id');
        $descuento = $f->sale_id ? (float) DB::table('sales')->where('id', $f->sale_id)->value('discount') : 0.0;

        return [
            'id' => $f->id,
            'chat_id' => $f->chat_id,
            'negocio' => DB::table('businesses')->where('id', $f->business_id)->value('name') ?? 'Sin negocio',
            'busines_id' => $f->business_id,
            'cliente' => $nombres[$f->buyer_user_id] ?? 'Sin cliente',
            'creada_por' => $nombres[$f->created_by] ?? null,
            'de' => $f->origin,
            'status' => $f->estado(),
            'ajustada' => $f->is_adjusted,
            'total' => $f->total(),
            'descuento' => round($descuento, 2),
            'cobrado' => round(max(0.0, $f->total() - $descuento), 2),
            'order_id' => $f->sale_id,
            'confirmada_at' => $f->confirmed_at?->toIso8601String(),
            'cancelada_at' => $f->cancelled_at?->toIso8601String(),
            'created_at' => $f->created_at?->toIso8601String(),
            'lineas' => $f->lineas->map(fn (LineaDePreorden $l) => [
                'producto' => $l->product_name,
                'product_id' => $l->product_id,
                'cantidad' => (float) $l->quantity,
                'precio' => (float) $l->unit_price,
                'por_plata' => $l->agreed_amount !== null,
                'importe' => $l->importe(),
                // Pesado en la preorden, en la unidad de venta; null si falta pesar o no va al peso.
                'pesado' => $l->weighed_qty === null ? null : [
                    'cantidad' => (float) $l->weighed_qty,
                    'at' => $l->weighed_at?->toIso8601String(),
                    'por' => $l->weighed_by !== null ? ($nombres[$l->weighed_by] ?? null) : null,
                ],
            ])->values()->all(),
            'eventos' => $f->eventos->sortBy('id')->map(fn (PreordenEvento $e) => [
                'accion' => $e->action,
                'quien' => $nombres[$e->user_id] ?? null,
                'antes' => $e->before_data,
                'despues' => $e->after_data,
                'at' => $e->created_at?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
