<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use Illuminate\Support\Collection;

// Solo entregas activas con GPS: sin entrega o sin ubicación no hay pin que se pueda seguir.
class TorreDeControl
{
    public function enRuta(?int $negocio = null, ?int $municipio = null): Collection
    {
        return PedidosComoAntes::tabla('o')
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            // JOIN y no left; por domiciliario para que cada pedido suyo herede su última posición.
            ->join('v_courier_current_locations as cl', 'cl.courier_id', '=', 'o.domiciliary_id')
            ->join('businesses as b', 'b.id', '=', 'o.busines_id')
            ->leftJoin('couriers as d', 'd.id', '=', 'o.domiciliary_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'd.user_id')
            ->leftJoin('sale_addresses as a', 'a.sale_id', '=', 'o.orderSales_id')
            ->when($negocio, fn ($q) => $q->where('o.busines_id', $negocio))
            ->when($municipio, fn ($q) => $q->where('b.municipality_id', $municipio))
            ->orderBy('o.sale_date')
            ->select([
                'o.orderSales_id as order_id',
                'o.state',
                'o.sale_date',
                'o.domiciliary_id',
                'b.id as business_id',
                'b.name as business_name',
                'b.municipality_id',
                'cu.name as courier_name',
                'a.recipient_name',
                'a.address_line as address',
                'a.complex_name',
            ])
            ->selectRaw('cl.latitude as courier_lat, cl.longitude as courier_lng, cl.created_at as seen_at')
            ->selectRaw('a.latitude as dest_lat, a.longitude as dest_lng')
            ->get();
    }
}
