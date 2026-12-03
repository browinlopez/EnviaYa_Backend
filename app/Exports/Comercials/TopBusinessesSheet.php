<?php

declare(strict_types=1);

namespace App\Exports\Comercials;

use App\Exports\Compartido\SinFormulas;
use App\Queries\PedidosComoAntes;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class TopBusinessesSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
{
    protected $start;

    protected $end;

    public function __construct($start, $end)
    {
        $this->start = $start;
        $this->end = $end;
    }

    public function collection()
    {
        return PedidosComoAntes::tabla('o')
            ->leftJoin('businesses as b', 'b.id', '=', 'o.busines_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->groupBy('o.busines_id', 'b.name')
            ->get(['b.name', DB::raw('COUNT(*) as total_orders'), DB::raw('SUM(o.total) as total_amount')])
            ->map(fn ($item) => [
                'Negocio' => $item->name ?? 'N/A',
                'Total Pedidos' => $item->total_orders,
                'Total Facturado' => $item->total_amount,
            ]);
    }

    public function headings(): array
    {
        return ['Negocio', 'Total Pedidos', 'Total Facturado'];
    }

    public function title(): string
    {
        return 'Top Negocios';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:C1')->getFont()->setBold(true);
        $sheet->setAutoFilter($sheet->calculateWorksheetDimension());

        return [];
    }
}
