<?php

declare(strict_types=1);

namespace App\Http\Controllers\Product;

use App\Http\Controllers\Concerns\ComprobarPertenencia;
use App\Http\Controllers\Controller;
use App\Http\Requests\Product\MasVendidosDelNegocioRequest;
use App\Http\Resources\Producto\ProductoMasVendidoResource;
use App\Models\Order\OrdersSalesDetail;
use App\Models\Product\ProductBusiness;

class DestacadosDeProductoController extends Controller
{
    use ComprobarPertenencia;

    public function mostPopularProducts(MasVendidosDelNegocioRequest $request)
    {
        // Unidades vendidas y precios son datos del negocio: solo los lee su dueño o el equipo.
        if ($no = $this->negarNegocioAjeno($request, $request->business_id)) {
            return $no;
        }

        $limit = $request->get('limit', 10); // por defecto top 10

        // Lo que va al peso cuenta 1 por línea, como el `amount` de antes; lo demás, sus unidades.
        $products = OrdersSalesDetail::withoutEagerLoads()
            ->selectRaw("product_id, SUM(CASE WHEN sale_unit = 'unit' THEN quantity ELSE 1 END) as total_ordered")
            ->where('business_id', $request->business_id)
            ->with('product') // para traer datos del producto
            ->groupBy('product_id')
            ->orderByDesc('total_ordered')
            ->take($limit)
            ->get();

        // Precio actual de cada producto en este negocio
        $prices = ProductBusiness::where('business_id', $request->business_id)
            ->whereIn('product_id', $products->pluck('product_id'))
            ->get()
            ->mapWithKeys(fn (ProductBusiness $o) => [$o->product_id => $o->price]);

        $formatted = $products->map(fn ($item) => (new ProductoMasVendidoResource(
            $item, (float) ($prices[$item->product_id] ?? 0),
        ))->resolve());

        return response()->json([
            'message' => 'Productos más populares del negocio',
            'products' => $formatted,
        ]);
    }
}
