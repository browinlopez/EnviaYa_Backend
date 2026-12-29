<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Lo devuelto y lo cambiado por dañado en unos días: lo leen el Cierre del día y Cuánto te queda.
class DevolucionesDelPeriodo
{
    /** @return array<string, mixed> */
    public function de(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        // Por el día en que se devolvió, no el de la venta: así sale en la caja de ese día.
        $devoluciones = DB::table('returns')->where('business_id', $negocio)
            ->whereIn('status', CuentaDeLaDevolucion::HECHAS)->whereBetween('created_at', [$desde, $hasta])
            ->get(['id', 'sale_id', 'amount', 'store_amount', 'platform_fee_back', 'gateway_fee', 'gateway_fee_payer',
                'paid_by_store', 'settlement_adjustment', 'damaged_cost']);
        $ids = $devoluciones->pluck('id')->all();
        $salidas = $this->porDonde($ids);
        $cambios = DB::table('sale_exchanges')->where('business_id', $negocio)->where('mode', 'mismo')
            ->whereBetween('created_at', [$desde, $hasta])->get(['quantity', 'damaged_cost']);

        $boldDeLaTienda = round((float) $devoluciones->where('gateway_fee_payer', 'store')->sum('gateway_fee'), 2);
        // Lo que la tienda puso o guarda (caja, fiado, saldo, su transferencia): no pasa por el corte.
        $deLaTienda = round((float) $devoluciones->sum(fn ($d) => (float) $d->store_amount - (float) $d->platform_fee_back
            + ($d->gateway_fee_payer === 'store' ? (float) $d->gateway_fee : 0.0) - (float) $d->settlement_adjustment), 2);

        return [
            'cuantas' => $devoluciones->count(),
            'total' => round((float) $devoluciones->sum('amount'), 2),
            // Lo devuelto a saldo sí resta de lo vendido: si no, al usarlo se contaría dos veces.
            'resta_a_tus_ventas' => round((float) $devoluciones->sum('store_amount'), 2),
            // No es plata que salió: la tienda la guarda para la próxima compra del cliente.
            'saldo_generado' => $salidas['saldo'],
            'comision_devuelta' => round((float) $devoluciones->sum('platform_fee_back'), 2),
            'comision_bold' => $boldDeLaTienda,
            'resta_al_corte' => round((float) $devoluciones->sum('settlement_adjustment'), 2),
            'por_donde' => $salidas,
            // Lo de la tienda que volvió por transferencia: sale de lo que ya tenía en su cuenta.
            'transferencia_de_la_tienda' => round($deLaTienda - $salidas['caja'] - $salidas['fiado'] - $salidas['saldo'], 2),
            'costo_devuelto' => $this->costoDevuelto($ids),
            'perdida_por_danados' => round((float) $devoluciones->sum('damaged_cost') + (float) $cambios->sum('damaged_cost'), 2),
            'cambios_danados' => [
                'cuantos' => $cambios->count(),
                'unidades' => round((float) $cambios->sum('quantity'), 3),
                'costo' => round((float) $cambios->sum('damaged_cost'), 2),
            ],
        ];
    }

    // Cada refund dice por dónde salió con su marca; sin marca, Bold o el equipo aún lo hacen.
    /**
     * @param  list<int>  $ids
     * @return array{caja: float, saldo: float, fiado: float, tienda: float, bold: float, por_hacer_a_mano: float}
     */
    private function porDonde(array $ids): array
    {
        $refunds = $ids === [] ? new Collection : DB::table('payment_refunds')->whereIn('return_id', $ids)
            ->where('status', '<>', 'failed')->get(['amount', 'provider_refund_id']);
        $suma = fn (callable $si) => round((float) $refunds->filter($si)->sum('amount'), 2);
        $marca = fn (string $m) => fn ($r) => str_starts_with((string) $r->provider_refund_id, $m);
        $aMano = fn ($r) => $r->provider_refund_id === null || str_starts_with((string) $r->provider_refund_id, 'manual:');

        return [
            'caja' => $suma($marca(RegistroDeLaDevolucion::POR_CAJA)),
            'saldo' => $suma($marca(RegistroDeLaDevolucion::POR_SALDO)),
            'fiado' => $suma($marca(RegistroDeLaDevolucion::POR_FIADO)),
            // La transferencia que hace el tendero desde su cuenta, hecha o aún por hacer.
            'tienda' => $suma($marca(RegistroDeLaDevolucion::POR_LA_TIENDA)),
            'bold' => $suma(fn ($r) => ! $aMano($r) && ! preg_match('/^(caja|saldo|fiado|tienda):/', (string) $r->provider_refund_id)),
            'por_hacer_a_mano' => $suma($aMano),
        ];
    }

    /** @param list<int> $ids */
    private function costoDevuelto(array $ids): float
    {
        if ($ids === []) {
            return 0.0;
        }

        // El costo de lo devuelto ya no es costo de lo vendido; lo dañado vuelve como pérdida aparte.
        return round((float) DB::table('return_items as ri')->join('sale_items as si', 'si.id', '=', 'ri.sale_item_id')
            ->leftJoin('business_products as bp', 'bp.id', '=', 'si.business_product_id')
            ->whereIn('ri.return_id', $ids)->sum(DB::raw('ri.quantity * coalesce(si.unit_cost, bp.unit_cost, 0)')), 2);
    }
}
