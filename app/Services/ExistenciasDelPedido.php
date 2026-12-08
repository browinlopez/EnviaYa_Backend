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

    // La reserva vencida, o la de un lote que se venció, no se consume: se aparta otra vez.
    public function consumir(OrdersSales $pedido, ?int $autor): void
    {
        foreach ($this->lineas($pedido) as $linea) {
            $vencidas = DB::table('inventory_reservations')->where('sale_item_id', $linea)->where('status', 'active')
                ->whereRaw('expires_at <= clock_timestamp()')->update(['status' => 'expired']);
            $deLoteVencido = $this->soltarLasDeLoteVencido($linea);

            // ADR-005, excepción: sin lote vendible sale del saldo suelto, aunque quede negativo.
            if ($vencidas + $deLoteVencido > 0) {
                $this->inventario->reservar($linea);
            }

            $this->inventario->consumir($linea, $autor);
        }
    }

    // El mismo corte que `apply_inventory_movement`: la fecha en la zona horaria de la tienda.
    private function soltarLasDeLoteVencido(int $linea): int
    {
        $loteVencido = fn ($q) => $q->from('inventory_batches as b')
            ->join('businesses as biz', 'biz.id', '=', 'r.business_id')
            ->whereColumn('b.id', 'r.batch_id')
            ->whereRaw('b.expiration_date < (clock_timestamp() AT TIME ZONE biz.timezone)::date');

        return DB::table('inventory_reservations as r')->where('r.sale_item_id', $linea)->where('r.status', 'active')
            ->whereExists($loteVencido)->update(['status' => 'released']);
    }

    /** @return list<int> */
    private function lineas(OrdersSales $pedido): array
    {
        return DB::table('sale_items')->where('sale_id', $pedido->id)->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
    }
}
