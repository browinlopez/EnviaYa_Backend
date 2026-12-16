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
        $dias = max(1, (int) Ajustes::valor('operacion.comision_conjunto_ventana_dias'));
        $desde = Carbon::now()->subDays($dias);

        $pedidos = DB::table('sales')
            ->where('complex_id', $complexId)
            ->where('created_at', '>=', $desde)
            ->count();

        $promedioDiario = $pedidos / $dias;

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
