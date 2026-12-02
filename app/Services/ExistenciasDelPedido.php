<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Services\Inventario\InventarioV3;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

// ADR-004 §3 y ADR-005 §5: se aparta al pedir, se descuenta al entregar y se suelta al cancelar.
class ExistenciasDelPedido
{
    public function __construct(private readonly InventarioV3 $inventario) {}

    // Un programado aparta hasta un día después de su hora, aunque pase de las 48 horas de siempre.
    public function descontar(OrdersSales $pedido, ?CarbonInterface $programado = null): void
    {
        $vence = now()->addHours(InventarioV3::HORAS_DE_LA_RESERVA);

        if ($programado !== null && $programado->copy()->addDay()->gt($vence)) {
            $vence = $programado->copy()->addDay();
        }

        foreach ($this->lineas($pedido) as $linea) {
            $this->inventario->reservar($linea, $vence);
        }
    }

    public function devolver(OrdersSales $pedido): void
    {
        foreach ($this->lineas($pedido) as $linea) {
            $this->inventario->liberar($linea);
        }
    }

    // Una reserva vencida no se consume: se marca vencida y se aparta otra vez antes de descontar.
    public function consumir(OrdersSales $pedido, ?int $autor): void
    {
        foreach ($this->lineas($pedido) as $linea) {
            $vencidas = DB::table('inventory_reservations')->where('sale_item_id', $linea)->where('status', 'active')
                ->whereRaw('expires_at <= clock_timestamp()')->update(['status' => 'expired']);

            if ($vencidas > 0) {
                $this->inventario->reservar($linea);
            }

            $this->inventario->consumir($linea, $autor);
        }
    }

    /** @return list<int> */
    private function lineas(OrdersSales $pedido): array
    {
        return DB::table('sale_items')->where('sale_id', $pedido->id)->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
    }
}
