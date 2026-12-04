<?php

declare(strict_types=1);

namespace Tests\V3\Negocio;

use App\Models\Business;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Tests\V3\Identidad\Personas;

// Pedidos de la app con la fecha puesta al crearlos: un trigger congela `sales.created_at` después.
final class PedidosFechados
{
    public const NUEVO = 'nuevo';

    public const ACEPTADO = 'aceptado';

    public const CANCELADO = 'cancelado';

    public static function comprador(): int
    {
        return (int) DB::table('buyers')->where('user_id', Personas::con(1)->getKey())->value('id');
    }

    public static function crear(
        Business $negocio,
        int $comprador,
        CarbonInterface $hecho,
        string $estado = self::NUEVO,
        ?CarbonInterface $programado = null,
    ): int {
        $venta = (int) DB::table('sales')->insertGetId([
            'business_id' => $negocio->id,
            'buyer_id' => $comprador,
            'channel' => 'app',
            'fulfillment_type' => 'delivery',
            'status' => 'pending',
            'subtotal' => 10000,
            'created_at' => $hecho,
            'accepted_at' => $estado === self::NUEVO ? null : $hecho,
        ]);

        DB::table('sale_fulfillments')->insert([
            'sale_id' => $venta,
            'business_id' => $negocio->id,
            'type' => 'delivery',
            'scheduled_at' => $programado,
        ]);

        // La V3 solo deja nacer ventas pendientes: lo cerrado llega por su transición.
        if ($estado === self::CANCELADO) {
            DB::table('sale_fulfillments')->where('sale_id', $venta)->update(['status' => 'cancelled']);
            DB::table('sales')->where('id', $venta)->update(['status' => 'cancelled', 'cancelled_at' => $hecho]);
        }

        return $venta;
    }
}
