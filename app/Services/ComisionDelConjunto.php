<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * El porcentaje que gana un conjunto por los pedidos que se entregan dentro de
 * él (P11). El tramo (3, 4 o 5%) lo decide el volumen promedio diario del
 * conjunto; la comisión se calcula sobre la tarifa base del domicilio, sin
 * importar descuento ni domicilio gratis. Apagado el ajuste maestro, no
 * congela nada.
 */
class ComisionDelConjunto
{
    public function activa(): bool
    {
        return (bool) Ajustes::valor('operacion.comision_conjunto_activa');
    }

    public function tramo(int $complexId): float
    {
        $ventana = max(1, (int) Ajustes::valor('operacion.comision_conjunto_ventana_dias'));

        // Solo los entregados: cada reintento de pago deja un pedido cancelado o en borrador.
        $entregados = DB::table('sales')->where('complex_id', $complexId)->where('status', 'completed');
        $pedidos = (clone $entregados)->where('created_at', '>=', Carbon::now()->subDays($ventana))->count();
        $primero = (clone $entregados)->min('created_at');

        // Un conjunto nuevo se mide por los días que lleva, no por la ventana entera.
        $lleva = $primero !== null ? (int) ceil(abs(Carbon::parse($primero)->diffInSeconds(Carbon::now())) / 86400) : $ventana;
        $promedioDiario = $pedidos / min($ventana, max(1, $lleva));

        if ($promedioDiario > (int) Ajustes::valor('operacion.comision_conjunto_umbral_alto')) {
            return (float) Ajustes::valor('operacion.comision_conjunto_pct_alto');
        }

        if ($promedioDiario > (int) Ajustes::valor('operacion.comision_conjunto_umbral_medio')) {
            return (float) Ajustes::valor('operacion.comision_conjunto_pct_medio');
        }

        return (float) Ajustes::valor('operacion.comision_conjunto_pct_bajo');
    }

    /**
     * Lo que se congela en el pedido: a qué conjunto pertenece y cuánto gana.
     *
     * @return array{complex_id: int|null, fee: float}
     */
    public function para(?int $complexId, float $tarifaBase): array
    {
        if (! $this->activa() || $complexId === null || $tarifaBase <= 0) {
            return ['complex_id' => null, 'fee' => 0.0];
        }

        return ['complex_id' => $complexId, 'fee' => round($tarifaBase * $this->tramo($complexId), 2)];
    }
}
