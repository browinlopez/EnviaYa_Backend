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

class IncomeDomiciliarySheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
{
    protected $domiciliary_id;

    protected $date_start;

    protected $date_end;

    public function __construct($domiciliary_id, $date_start, $date_end)
    {
        $this->domiciliary_id = $domiciliary_id;
        $this->date_start = $date_start;
        $this->date_end = $date_end;
    }

    public function collection()
    {
        return CobrosDeLosPedidos::entre($this->date_start, $this->date_end)
            ->join('couriers as d', 'd.id', '=', 'p.domiciliary_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->when($this->domiciliary_id, fn ($q) => $q->where('p.domiciliary_id', $this->domiciliary_id))
            ->select(
                DB::raw(SqlPortable::anioMes('p.payment_date').' as mes'),
                'u.name as domiciliario',
                DB::raw('COUNT(DISTINCT '.DB::getQueryGrammar()->wrap('p.orderSales_id').') as pedidos'),
                DB::raw('SUM(p.domicilio) as total_domiciliario')
            )
            ->groupBy('mes', 'u.name')
            ->orderBy('mes')
            ->get();
    }

    public function title(): string
    {
        return 'Pagos Domiciliarios';
    }

    public function headings(): array
    {
        return ['Mes', 'Domiciliario', 'Pedidos', 'Total pagado'];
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
