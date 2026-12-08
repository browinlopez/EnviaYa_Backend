<?php

declare(strict_types=1);

namespace App\Exports\Financial;

use App\Exports\Compartido\SinFormulas;
use App\Support\SqlPortable;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class PaymentsToStoreSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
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

    public function collection()
    {
        // Lo girado de verdad (ADR-009 §2): pagos `paid` de cortes de negocio, por el mes del giro.
        $giros = DB::table('payouts as po')
            ->join('settlements as st', 'st.id', '=', 'po.settlement_id')
            ->where('st.type', 'business')
            ->where('po.status', 'paid')
            ->whereBetween('po.paid_at', [$this->date_start, $this->date_end])
            ->when($this->business_id, fn ($q) => $q->where('st.business_id', $this->business_id))
            ->groupBy('mes', 'st.id', 'st.business_id')
            ->select(
                DB::raw(SqlPortable::anioMes('po.paid_at').' as mes'),
                'st.business_id',
                DB::raw('(SELECT COUNT(*) FROM settlement_items si WHERE si.settlement_id = st.id) as pedidos'),
                DB::raw('SUM(po.amount) as pagado')
            );

        return DB::query()->fromSub($giros, 'g')
            ->join('businesses as b', 'b.id', '=', 'g.business_id')
            ->groupBy('g.mes', 'b.name')
            ->orderBy('g.mes')
            ->get([
                'g.mes',
                'b.name as negocio',
                DB::raw('SUM(g.pedidos) as pedidos'),
                DB::raw('SUM(g.pagado) as total_tendero'),
            ]);
    }

    public function title(): string
    {
        return 'Pagos a negocios';
    }

    public function headings(): array
    {
        return ['Mes', 'Negocio', 'Pedidos', 'Total pagado'];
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
