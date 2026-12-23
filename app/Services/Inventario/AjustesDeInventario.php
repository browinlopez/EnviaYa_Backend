<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use Illuminate\Support\Facades\DB;

// Sin fila es todo apagado: quien no lleva inventario no nota nada.
final class AjustesDeInventario
{
    public const DEFECTO = [
        'low_stock_alerts' => false,
        'expiry_alerts' => false,
        'expiry_days' => 30,
        'waitlist' => false,
        'purchases' => false,
        'default_min_stock' => 5,
    ];

    /** @return array{low_stock_alerts: bool, expiry_alerts: bool, expiry_days: int, waitlist: bool, purchases: bool, default_min_stock: int} */
    public function de(int $negocioId): array
    {
        $fila = DB::table('business_inventory_settings')->where('business_id', $negocioId)->first();

        return $fila === null ? self::DEFECTO : [
            'low_stock_alerts' => (bool) $fila->low_stock_alerts,
            'expiry_alerts' => (bool) $fila->expiry_alerts,
            'expiry_days' => (int) $fila->expiry_days,
            'waitlist' => (bool) $fila->waitlist,
            'purchases' => (bool) $fila->purchases,
            'default_min_stock' => (int) $fila->default_min_stock,
        ];
    }

    /**
     * @param  array<string, mixed>  $cambios
     * @return array<string, bool|int>
     */
    public function guardar(int $negocioId, array $cambios, ?int $autor): array
    {
        $nuevos = array_merge($this->de($negocioId), array_intersect_key($cambios, self::DEFECTO));

        DB::table('business_inventory_settings')->upsert(
            [array_merge($nuevos, ['business_id' => $negocioId, 'updated_by' => $autor, 'updated_at' => now()])],
            ['business_id'],
        );

        return $this->de($negocioId);
    }
}
