<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\AsignacionDeEntrega;
use App\Models\Order\OrdersSales;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Los pedidos de la V3 con las columnas de `orderssales` que leen reportes y tableros (ADR-005 §1).
final class PedidosComoAntes
{
    /** `DB::table('orderssales as o')` de antes, ya sin borradores. */
    public static function tabla(string $alias = 'o'): Builder
    {
        return DB::query()->fromSub(self::consulta(), $alias);
    }

    public static function consulta(): Builder
    {
        $domiciliario = '(SELECT a.courier_id FROM delivery_assignments a WHERE a.sale_id = sales.id AND (a.end_reason IS NULL'
            ." OR a.end_reason <> '".AsignacionDeEntrega::DEVUELTO."') ORDER BY a.id DESC LIMIT 1)";

        return DB::table('sales')
            ->leftJoin('sale_fulfillments as f', 'f.sale_id', '=', 'sales.id')
            ->leftJoin('sale_addresses as sa', 'sa.sale_id', '=', 'sales.id')
            ->leftJoin('user_addresses as ua', 'ua.id', '=', 'sa.user_address_id')
            ->whereIn('sales.channel', OrdersSales::CANALES_DE_PEDIDO)
            ->where('sales.status', '!=', 'draft')
            ->whereRaw(OrdersSales::NUNCA_FUE_PEDIDO_SQL)
            ->select([
                'sales.id as orderSales_id', 'sales.business_id as busines_id', 'sales.buyer_id',
                DB::raw('('.OrdersSales::ESTADO_SQL.') as state'), 'sales.created_at as sale_date', 'f.dispatched_at',
                DB::raw(OrdersSales::FECHA_DE_ENTREGA_SQL.' as delivery_date'), 'f.promised_minutes', 'sales.total',
                'sales.subtotal', 'sales.delivery_fee as domicilio', 'sales.courier_fee as domiciliary_fee',
                'sales.discount', DB::raw($domiciliario.' as domiciliary_id'),
                // La puerta es la copia que guardó la venta; el conjunto, el de la dirección de la que salió.
                'sa.user_address_id as address_id', 'ua.complex_id', 'sa.tower', 'sa.apartment',
                'sales.complex_fee', 'sales.platform_fee', 'sales.same_complex_delivery',
            ]);
    }
}
