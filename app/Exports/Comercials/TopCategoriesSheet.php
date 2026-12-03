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

class TopCategoriesSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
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
            ->join('sale_items as d', 'd.sale_id', '=', 'o.orderSales_id')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->groupBy('c.name')
            ->orderByDesc('total_items')
            ->get(['c.name', DB::raw('COUNT(d.id) as total_items')]);
    }

    public function headings(): array
    {
        return ['Categoría', 'Items Vendidos'];
    }

    public function title(): string
    {
        return 'Top Categorías';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:B1')->getFont()->setBold(true);
        $sheet->setAutoFilter($sheet->calculateWorksheetDimension());

        return [];
    }
}
