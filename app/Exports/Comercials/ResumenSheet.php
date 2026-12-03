<?php

declare(strict_types=1);

namespace App\Exports\Comercials;

use App\Exports\Compartido\SinFormulas;
use App\Queries\PedidosComoAntes;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class ResumenSheet extends SinFormulas implements FromArray, WithStyles, WithTitle
{
    protected $start;

    protected $end;

    public function __construct($start, $end)
    {
        $this->start = $start;
        $this->end = $end;
    }

    public function array(): array
    {
        $delPeriodo = fn () => PedidosComoAntes::tabla('o')->whereBetween('o.sale_date', [$this->start, $this->end]);

        $avgTicket = $delPeriodo()->avg('o.total');
        $buyersIds = $delPeriodo()->distinct()->pluck('o.buyer_id');
        $totalActiveUsers = $buyersIds->count();

        $newUsers = DB::query()->fromSub(PedidosComoAntes::tabla('o')
            ->whereIn('o.buyer_id', $buyersIds->all() ?: [0])
            ->groupBy('o.buyer_id')
            ->havingRaw('MIN(o.sale_date) BETWEEN ? AND ?', [$this->start, $this->end])
            ->select('o.buyer_id'), 'n')->count();

        $recurrentUsers = $totalActiveUsers - $newUsers;

        $businessWithOrders = $delPeriodo()->distinct()->count('o.busines_id');
        $inactiveBusinesses = DB::table('businesses')->count() - $businessWithOrders;

        $repeatCustomers = DB::query()->fromSub($delPeriodo()->groupBy('o.buyer_id')->havingRaw('COUNT(*) > 1')
            ->select('o.buyer_id'), 'r')->count();

        $repeatRate = $totalActiveUsers > 0 ? round(($repeatCustomers / $totalActiveUsers) * 100, 2) : 0;

        // CAC simple
        $adSpend = 1000000;
        $CAC = $totalActiveUsers > 0 ? $adSpend / $totalActiveUsers : 0;

        return [
            ['Indicador', 'Valor'],
            ['Ticket promedio', $avgTicket],
            ['Usuarios nuevos', $newUsers],
            ['Usuarios recurrentes', $recurrentUsers],
            ['Tasa repetición (%)', $repeatRate],
            ['Negocios activos', $businessWithOrders],
            ['Negocios inactivos', $inactiveBusinesses],
            ['CAC', $CAC],
        ];
    }

    public function title(): string
    {
        return 'Resumen';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);

        return [];
    }
}
