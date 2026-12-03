<?php

declare(strict_types=1);

namespace App\Exports\Financial;

use App\Exports\Compartido\SinFormulas;
use App\Queries\CobrosDeLosPedidos;
use App\Support\SqlPortable;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class IncomeBusinessSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
{
    protected $business_id;

    protected $date_start;

    protected $date_end;

    public function __construct($business_id, $date_start, $date_end)
    {
        $this->business_id = $business_id;
        $this->date_start = $date_start;
        $this->date_end = $date_end;
    }

    public function headings(): array
    {
        return ['Mes', 'Negocio', 'Pedidos', 'Total ingresos'];
    }

    public function collection()
    {
        return CobrosDeLosPedidos::entre($this->date_start, $this->date_end)
            ->join('businesses as b', 'b.id', '=', 'p.busines_id')
            ->when($this->business_id, fn ($q) => $q->where('p.busines_id', $this->business_id))
            ->select(
                DB::raw(SqlPortable::anioMes('p.payment_date').' as mes'),
                'b.name as negocio',
                DB::raw('COUNT(DISTINCT '.DB::getQueryGrammar()->wrap('p.orderSales_id').') as pedidos'),
                DB::raw('SUM(p.net_paid) as total_ingresos')
            )
            ->groupBy('mes', 'b.name')
            ->orderBy('mes')
            ->get();
    }

    public function title(): string
    {
        return 'Ingresos negocio (mensual)';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);
        $sheet->setAutoFilter('A1:D1');
        foreach (range('A', 'D') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }
}
