<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\MasCompradosRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Decisión del dueño (2026-12-29): «más comprados» ordena Mostrador, Armar pedido y Productos.
class MasCompradosController extends Controller
{
    // Veces que entró en una compra y no unidades: libras, kilos y unidades no se pueden sumar.
    public function index(MasCompradosRequest $request): JsonResponse
    {
        $negocioId = (int) $request->attributes->get('busines_id');
        $dias = (int) ($request->validated()['dias'] ?? 30);

        $filas = DB::table('sale_items as d')
            ->join('sales as s', 's.id', '=', 'd.sale_id')
            ->leftJoin('sale_fulfillments as f', 'f.sale_id', '=', 's.id')
            ->where('s.business_id', $negocioId)
            ->where('s.created_at', '>=', now()->subDays($dias)->startOfDay())
            // Lo vendido de verdad: el Mostrador cobrado y el pedido entregado; nada cancelado.
            ->where(fn ($q) => $q->where('s.status', 'completed')->orWhere('f.status', 'fulfilled'))
            ->where('s.status', '!=', 'cancelled')
            ->groupBy('d.product_id')
            ->orderByDesc('veces')
            ->orderBy('d.product_id')
            ->get(['d.product_id', DB::raw('COUNT(DISTINCT d.sale_id) as veces')]);

        return response()->json(['data' => [
            'dias' => $dias,
            'productos' => $filas->map(fn ($f) => ['product_id' => (int) $f->product_id, 'veces' => (int) $f->veces])->values(),
        ]]);
    }
}
