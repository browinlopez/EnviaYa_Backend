<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Services\Ventas\CicloDeLaVenta;
use Illuminate\Support\Facades\DB;

// El QR sin pagar se anula al volver a pagar: su crédito, cupón y reservas cambiaban el total.
class IntentoAnteriorDelCobro
{
    public function __construct(private readonly CicloDeLaVenta $ciclo) {}

    public function soltar(int $compradorId, int $negocioId): int
    {
        $ventas = OrdersSales::query()
            ->where('buyer_id', $compradorId)
            ->where('business_id', $negocioId)
            ->where('channel', 'app')
            ->where('status', 'draft')
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('payments as p')
                ->whereColumn('p.sale_id', 'sales.id')->where('p.status', 'succeeded'))
            ->lockForUpdate()
            ->get();

        foreach ($ventas as $venta) {
            $this->ciclo->cancelar($venta, null, 'Se volvió a intentar el pago');
        }

        return $ventas->count();
    }

    // Para cotizar: lo que costaría con el intento viejo anulado, sin anularlo de verdad.
    /**
     * @template T
     *
     * @param  callable(): T  $calcular
     * @return T
     */
    public function comoSiSeSoltara(?int $compradorId, int $negocioId, callable $calcular): mixed
    {
        DB::beginTransaction();

        try {
            if ($compradorId !== null) {
                $this->soltar($compradorId, $negocioId);
            }

            return $calcular();
        } finally {
            DB::rollBack();
        }
    }
}
