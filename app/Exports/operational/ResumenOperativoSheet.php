<?php

declare(strict_types=1);

namespace App\Exports\operational;

use App\Exports\Compartido\SinFormulas;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;

class ResumenOperativoSheet extends SinFormulas implements FromArray, WithTitle
{
    public function __construct(protected $start, protected $end) {}

    public function array(): array
    {
        $delPeriodo = fn () => PedidosComoAntes::tabla('o')->whereBetween('o.sale_date', [$this->start, $this->end]);

        $tiempos = $delPeriodo()->whereNotNull('o.delivery_date')->get(['o.sale_date', 'o.delivery_date'])
            ->map(fn ($o) => Carbon::parse($o->delivery_date)->diffInMinutes(Carbon::parse($o->sale_date), true))
            ->filter();

        $promedioEntrega = $tiempos->avg() ?? 0;
        $cancelados = $delPeriodo()->where('o.state', OrdersSales::CANCELADO)->count();
        $totalPedidos = $delPeriodo()->count();

        return [
            ['Indicador', 'Valor'],
            ['Tiempo Promedio de Entrega (min)', round($promedioEntrega, 1)],
            ['Tasa de Cancelaciones (%)', $totalPedidos ? round(($cancelados / $totalPedidos) * 100, 2) : 0],
        ];
    }

    public function title(): string
    {
        return 'Resumen';
    }
}
