<?php

declare(strict_types=1);

namespace App\Exports\Financial;

use App\Exports\Compartido\SinFormulas;
use App\Queries\CobrosDeLosPedidos;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OrdersDetailSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
{
    protected $business_id;

    protected $domiciliary_id;

    protected $date_start;

    protected $date_end;

    public function __construct($business_id, $domiciliary_id, $date_start, $date_end)
    {
        $this->business_id = $business_id;
        $this->domiciliary_id = $domiciliary_id;
        $this->date_start = $date_start;
        $this->date_end = $date_end;
    }

    public function collection()
    {
        return CobrosDeLosPedidos::entre($this->date_start, $this->date_end)
            ->join('businesses as b', 'b.id', '=', 'p.busines_id')
            ->join('couriers as d', 'd.id', '=', 'p.domiciliary_id')
            ->join('users as u', 'u.id', '=', 'd.user_id')
            ->when($this->business_id, fn ($q) => $q->where('p.busines_id', $this->business_id))
            ->when($this->domiciliary_id, fn ($q) => $q->where('p.domiciliary_id', $this->domiciliary_id))
            ->orderBy('p.payment_date')
            ->get([
                'p.payment_date as fecha_pago',
                'p.orderSales_id as pedido_id',
                'b.name as negocio',
                'u.name as domiciliario',
                'p.subtotal',
                'p.domicilio as valor_domicilio',
                'p.discount as descuento',
                'p.total',
            ]);
    }

    public function title(): string
    {
        return 'Detalle Órdenes';
    }

    public function headings(): array
    {
        return [
            'Fecha Pago',
            'Pedido ID',
            'Negocio',
            'Domiciliario',
            'Subtotal',
            'Valor Domicilio',
            'Descuento',
            'Total',
        ];
    }

    public function styles(Worksheet $sheet)
    {
        // Negrita en encabezados
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        // Filtros automáticos
        $sheet->setAutoFilter('A1:H1');
        // Ajustar ancho
        foreach (range('A', 'H') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
    }
}
