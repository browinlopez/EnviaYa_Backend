<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Order\OrdersSales;
use Illuminate\Support\Collection;

/**
 * LA TORRE DE CONTROL: LAS ENTREGAS QUE IMPORTAN AHORA.
 *
 * No son «todos los domiciliarios». Son los que de verdad hay que mirar: los que
 * llevan una entrega ACTIVA y están compartiendo su ubicación. Por eso el cruce
 * con `v_courier_current_locations` es un JOIN (no un left): un domiciliario en
 * turno pero sin entrega, o uno repartiendo con el GPS apagado, no pinta un pin
 * que no se puede seguir.
 *
 * Trae, por pedido en ruta, dónde está el domiciliario y a dónde va, para pintar
 * la moto, el destino y la línea entre ambos; y cuánto lleva el pedido, para el
 * semáforo del que va tarde. Se puede acotar a una ciudad o a un negocio.
 */
class TorreDeControl
{
    public function enRuta(?int $negocio = null, ?int $municipio = null): Collection
    {
        return PedidosComoAntes::tabla('o')
            ->whereIn('o.state', OrdersSales::ACTIVOS)
            // El que comparte ubicación: la vista trae la ÚLTIMA posición por
            // domiciliario, así que se cruza por domiciliario (no por venta) para
            // que cada pedido suyo en ruta herede dónde está ahora.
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
