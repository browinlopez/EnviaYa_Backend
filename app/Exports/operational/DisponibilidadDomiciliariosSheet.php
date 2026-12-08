<?php

declare(strict_types=1);

namespace App\Exports\operational;

use App\Exports\Compartido\SinFormulas;
use App\Models\Domiciliary;
use App\Models\Order\OrdersSales;
use App\Queries\PedidosComoAntes;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithTitle;

class DisponibilidadDomiciliariosSheet extends SinFormulas implements FromArray, WithTitle
{
    public function __construct(protected $start, protected $end) {}

    public function array(): array
    {
        $conectados = Domiciliary::where('is_available', true)->count();

        // Antes comparaba `state` con textos que no existían: los activos son `OrdersSales::ACTIVOS`.
        $pedidosActivos = PedidosComoAntes::tabla('o')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            ->count();

        return [
            ['Indicador', 'Valor'],
            ['Domiciliarios conectados', $conectados],
            ['Pedidos activos', $pedidosActivos],
        ];
    }

    public function title(): string
    {
        return 'Disponibilidad Domiciliarios';
    }
}
