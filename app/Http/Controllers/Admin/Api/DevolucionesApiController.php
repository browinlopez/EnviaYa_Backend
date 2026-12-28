<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Queries\DevolucionesDelPanel;
use App\Support\ListadoPaginado;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

// Devoluciones y saldo a favor de todas las tiendas: el panel los ve, la tienda los registra.
class DevolucionesApiController extends Controller
{
    public function devoluciones(Request $request): JsonResponse
    {
        $q = DevolucionesDelPanel::devoluciones((int) $request->query('business_id') ?: null, $request->query('destino'));

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['b.name', 'bu.name'],
            ordenables: ['created_at' => 'r.created_at', 'amount' => 'r.amount', 'id' => 'r.id'],
            ordenPorDefecto: 'created_at',
            resumen: fn ($filtrada) => DevolucionesDelPanel::resumenDeDevoluciones($filtrada),
            columnaDelPeriodo: 'r.created_at',
        ));
    }

    public function saldos(Request $request): JsonResponse
    {
        $q = DevolucionesDelPanel::saldos((int) $request->query('business_id') ?: null);

        return response()->json(ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['b.name', 'u.name', 'u.phone'],
            ordenables: ['balance' => 'v.balance', 'customer_name' => 'u.name'],
            ordenPorDefecto: 'balance',
            resumen: fn ($filtrada) => DevolucionesDelPanel::resumenDeSaldos($filtrada),
        ));
    }
}
