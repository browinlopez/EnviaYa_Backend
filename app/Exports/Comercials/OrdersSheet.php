<?php

declare(strict_types=1);

namespace App\Exports\Comercials;

use App\Exports\Compartido\SinFormulas;
use App\Queries\PedidosComoAntes;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class OrdersSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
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
        // Las cifras salen de la venta: en la V3 `payments` solo guarda lo cobrado (ADR-006).
        return PedidosComoAntes::tabla('o')
            ->leftJoin('buyers as bu', 'bu.id', '=', 'o.buyer_id')
            ->leftJoin('users as u', 'u.id', '=', 'bu.user_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'o.busines_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->orderBy('o.orderSales_id')
            ->get(['o.orderSales_id', 'u.name as cliente', 'b.name as negocio', 'o.subtotal', 'o.discount',
                'o.total', 'o.domicilio', 'o.sale_date'])
            ->map(fn ($order) => [
                'ID Pedido' => $order->orderSales_id,
                'Cliente' => $order->cliente ?? 'N/A',
                'Negocio' => $order->negocio ?? 'N/A',
                'Subtotal' => $order->subtotal ?? 0,
                'Descuento' => $order->discount ?? 0,
                'Total' => $order->total ?? 0,
                'Costo Domicilio' => $order->domicilio ?? 0,
                'Fecha' => $order->sale_date,
            ]);
    }

    public function headings(): array
    {
        return ['ID Pedido', 'Cliente', 'Negocio', 'Subtotal', 'Descuento', 'Total', 'Costo Domicilio', 'Fecha'];
    }

    public function title(): string
    {
        return 'Pedidos';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:H1')->getFont()->setBold(true);
        $sheet->setAutoFilter($sheet->calculateWorksheetDimension());

        return [];
    }
}
