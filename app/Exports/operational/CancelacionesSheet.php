<?php

declare(strict_types=1);

namespace App\Exports\operational;

use App\Exports\Compartido\SinFormulas;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

class CancelacionesSheet extends SinFormulas implements FromCollection, WithHeadings, WithTitle
{
    public function __construct(protected $start, protected $end) {}

    public function collection()
    {
        return PedidosComoAntes::tabla('o')
            ->leftJoin('buyers as bu', 'bu.id', '=', 'o.buyer_id')
            ->leftJoin('users as u', 'u.id', '=', 'bu.user_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'o.busines_id')
            ->leftJoin('couriers as d', 'd.id', '=', 'o.domiciliary_id')
            ->leftJoin('users as ud', 'ud.id', '=', 'd.user_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            // Antes comparaba con «cancelado» y `state` era un número: la hoja salía siempre vacía.
            ->where('o.state', OrdersSales::CANCELADO)
            ->orderBy('o.orderSales_id')
            ->get(['o.orderSales_id', 'u.name as cliente', 'b.name as negocio', 'ud.name as domiciliario', 'o.sale_date'])
            ->map(fn ($o) => [
                'Pedido' => $o->orderSales_id,
                'Cliente' => $o->cliente ?? 'N/A',
                'Negocio' => $o->negocio ?? 'N/A',
                'Domiciliario' => $o->domiciliario ?? 'N/A',
                'Fecha' => $o->sale_date,
            ]);
    }

    public function headings(): array
    {
        return ['Pedido', 'Cliente', 'Negocio', 'Domiciliario', 'Fecha'];
    }

    public function title(): string
    {
        return 'Cancelaciones';
    }
}
