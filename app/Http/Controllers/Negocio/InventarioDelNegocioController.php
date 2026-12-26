<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\Inventario\GuardarAjustesDeInventario;
use App\Http\Requests\Negocio\Inventario\MinimoDelProducto;
use App\Services\Inventario\AjustesDeInventario;
use App\Services\Inventario\AlertasDeInventario;
use App\Services\Inventario\VentaConInventario;
use App\Support\UnidadDeVenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Lo que la tienda encendió y lo que hoy pide atención; con todo apagado responde vacío.
class InventarioDelNegocioController extends Controller
{
    public function __construct(
        private readonly AjustesDeInventario $ajustes,
        private readonly AlertasDeInventario $alertas,
        private readonly VentaConInventario $venta,
    ) {}

    public function ajustes(Request $request): JsonResponse
    {
        $negocio = $this->negocio($request);

        return response()->json([
            'ajustes' => $this->ajustes->de($negocio),
            'waitlist_disponible' => false,
            'vende_con_inventario' => $this->venta->activa($negocio),
        ]);
    }

    public function guardar(GuardarAjustesDeInventario $request): JsonResponse
    {
        $negocio = $this->negocio($request);
        $datos = $request->validated();
        $ajustes = $this->ajustes->guardar($negocio, $datos, $request->user()?->getKey());

        if (array_key_exists('vende_con_inventario', $datos)) {
            $this->venta->cambiar($negocio, (bool) $datos['vende_con_inventario']);
        }

        return response()->json([
            'ajustes' => $ajustes,
            'waitlist_disponible' => false,
            'vende_con_inventario' => $this->venta->activa($negocio),
            'message' => 'Guardado.',
        ]);
    }

    public function alertas(Request $request): JsonResponse
    {
        return response()->json($this->alertas->de($this->negocio($request)));
    }

    public function minimo(MinimoDelProducto $request, int $id): JsonResponse
    {
        $oferta = DB::table('business_products')->where('business_id', $this->negocio($request))->where('product_id', $id)->first(['id', 'display_unit']);
        if ($oferta === null) {
            return response()->json(['message' => 'Ese producto no está en tu tienda.'], 404);
        }

        $minimo = $request->validated('min_stock');
        DB::table('business_products')->where('id', $oferta->id)->update(['min_stock' => $minimo]);

        return response()->json(['min_stock' => $minimo === null ? null : (float) $minimo, 'unidad' => UnidadDeVenta::factor($oferta->display_unit)]);
    }

    private function negocio(Request $request): int
    {
        return (int) $request->attributes->get('busines_id');
    }
}
