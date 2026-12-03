<?php

declare(strict_types=1);

namespace App\Exports\operational;

use App\Exports\Compartido\SinFormulas;
use App\Queries\PedidosComoAntes;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;

class CoberturaSheet extends SinFormulas implements FromCollection, WithHeadings, WithTitle
{
    public function __construct(protected $start, protected $end) {}

    public function collection()
    {
        return PedidosComoAntes::tabla('o')
            ->leftJoin('user_addresses as ua', 'ua.id', '=', 'o.address_id')
            ->leftJoin('municipalities as m', 'm.id', '=', 'ua.municipality_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->orderBy('o.orderSales_id')
            ->get(['o.orderSales_id', 'ua.latitude', 'ua.longitude', 'm.name'])
            ->map(fn ($o) => [
                'Pedido' => $o->orderSales_id,
                'Latitud' => $o->latitude,
                'Longitud' => $o->longitude,
                'Municipio' => $o->name,
            ]);
    }

    public function headings(): array
    {
        return ['Pedido', 'Latitud', 'Longitud', 'Municipio'];
    }

    public function title(): string
    {
        return 'Cobertura';
    }
}
