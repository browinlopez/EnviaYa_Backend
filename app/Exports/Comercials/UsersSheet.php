<?php

declare(strict_types=1);

namespace App\Exports\Comercials;

use App\Exports\Compartido\SinFormulas;
use App\Queries\PedidosComoAntes;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class UsersSheet extends SinFormulas implements FromCollection, WithHeadings, WithStyles, WithTitle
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
        // Nuevo es quien hizo su primer pedido de siempre dentro del periodo, como en el resumen.
        $primero = PedidosComoAntes::tabla('x')->groupBy('x.buyer_id')
            ->select('x.buyer_id', DB::raw('MIN(x.sale_date) as primero'));

        return PedidosComoAntes::tabla('o')
            ->leftJoinSub($primero, 'f1', 'f1.buyer_id', '=', 'o.buyer_id')
            ->leftJoin('v_sale_payment_totals as t', 't.sale_id', '=', 'o.orderSales_id')
            ->leftJoin('buyers as bu', 'bu.id', '=', 'o.buyer_id')
            ->leftJoin('users as u', 'u.id', '=', 'bu.user_id')
            ->whereBetween('o.sale_date', [$this->start, $this->end])
            ->groupBy('o.buyer_id', 'u.name', 'f1.primero')
            ->get([
                'u.name', 'f1.primero', DB::raw('COUNT(*) as pedidos'), DB::raw('COALESCE(SUM(t.net_paid), 0) as gastado'),
            ])
            ->map(fn ($u) => [
                'Usuario' => $u->name ?? 'N/A',
                'Tipo de Usuario' => $u->primero !== null && Carbon::parse($u->primero)->gte($this->start) ? 'Nuevo' : 'Recurrente',
                'Pedidos Realizados' => (int) $u->pedidos,
                'Total Gastado' => $u->gastado,
            ]);
    }

    public function headings(): array
    {
        return ['Usuario', 'Tipo de Usuario', 'Pedidos Realizados', 'Total Gastado'];
    }

    public function title(): string
    {
        return 'Usuarios';
    }

    public function styles(Worksheet $sheet)
    {
        $sheet->getStyle('A1:D1')->getFont()->setBold(true);

        return [];
    }
}
