<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Queries\DomiciliosGratis;
use App\Support\ListadoPaginado;
use App\Support\RangoDeFechas;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Cuánto le costaron a VeciPa'Ya los domicilios gratis en el periodo, por tienda y por pedido.
class DomiciliosGratisApiController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $q = DomiciliosGratis::pedidos(RangoDeFechas::delPanel($request), (int) $request->query('business_id') ?: null);

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['b.name', 'bu.name'],
            ordenables: ['created_at' => 'sales.created_at', 'delivery_subsidy' => 'sales.delivery_subsidy', 'order_id' => 'sales.id'],
            ordenPorDefecto: 'created_at',
            resumen: fn ($filtrada) => DomiciliosGratis::resumen($filtrada),
        ));
    }
}
