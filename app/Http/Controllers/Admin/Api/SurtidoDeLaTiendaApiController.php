<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SupervisionDeTiendasRequest;
use App\Http\Requests\Admin\SurtidoDeLaTiendaRequest;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Services\CatalogoDeProductos;
use App\Services\Inventario\CantidadInvalida;
use App\Services\Inventario\InventarioV3;
use App\Services\Inventario\SinExistencias;
use App\Services\Inventario\UnidadQueNoCambia;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Lo que vende una tienda, para darla de alta completa: quitar es apagar la oferta, nunca borrarla.
class SurtidoDeLaTiendaApiController extends Controller
{
    private const TOPE = 500;

    public function __construct(
        private readonly CatalogoDeProductos $catalogo,
        private readonly InventarioV3 $inventario,
    ) {}

    public function index(SupervisionDeTiendasRequest $request, int $id): JsonResponse
    {
        $this->existe($id);
        $texto = trim((string) $request->validated('q'));

        $ofertas = ProductBusiness::with('product:id,name,status')
            ->where('business_id', $id)->where('is_active', true)
            ->when($texto !== '', fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'ilike', '%'.$texto.'%')))
            ->limit(self::TOPE)->get()
            ->filter(fn (ProductBusiness $pb) => $pb->product !== null)
            ->map(fn (ProductBusiness $pb) => $this->forma($pb))
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values();

        return response()->json(['data' => $ofertas, 'tope' => self::TOPE]);
    }

    // Para elegir qué agregar: el catálogo que esa tienda puede ofrecer, marcando lo que ya vende.
    public function catalogo(SupervisionDeTiendasRequest $request, int $id): JsonResponse
    {
        $this->existe($id);

        return response()->json(['data' => $this->catalogo->buscar((string) $request->validated('q'), $id)]);
    }

    public function agregar(SurtidoDeLaTiendaRequest $request, int $id): JsonResponse
    {
        $this->existe($id);
        $datos = $request->validated();
        $productoId = (int) $datos['products_id'];

        // Lo propio de otra tienda no está en el catálogo de esta: la base tampoco dejaría ofrecerlo.
        $visible = Product::whereKey($productoId)
            ->where(fn ($q) => $q->whereNull('owner_business_id')->orWhere('owner_business_id', $id))
            ->exists();
        abort_unless($visible, 404, 'Ese producto no está en el catálogo.');

        return $this->seguro(function () use ($datos, $id, $productoId, $request) {
            $oferta = $this->catalogo->agregarATienda($id, $productoId, (float) $datos['price'],
                isset($datos['amount']) ? (float) $datos['amount'] : 0.0, [], $request->user()?->getKey());

            return response()->json(['message' => 'Producto agregado a la tienda.', 'data' => $this->forma($oferta)], 201);
        });
    }

    public function actualizar(SurtidoDeLaTiendaRequest $request, int $id, int $producto): JsonResponse
    {
        $oferta = $this->oferta($id, $producto);
        $datos = $request->validated();

        return $this->seguro(function () use ($oferta, $datos, $request) {
            DB::transaction(function () use ($oferta, $datos, $request) {
                if (isset($datos['price'])) {
                    $oferta->fill($this->catalogo->columnasDeLaOferta($oferta, (float) $datos['price'], []))->save();
                }
                // Por el kárdex y no a la columna: así el ajuste queda con autor y se puede rastrear.
                if (isset($datos['amount'])) {
                    $this->inventario->ajustarA($oferta, (float) $datos['amount'], $request->user()?->getKey());
                }
            });

            return response()->json(['message' => 'Producto actualizado.', 'data' => $this->forma($oferta->fresh() ?? $oferta)]);
        });
    }

    public function retirar(int $id, int $producto): JsonResponse
    {
        $oferta = $this->oferta($id, $producto);
        $oferta->fill(['is_active' => false])->save();

        return response()->json(['message' => 'Producto retirado de la tienda. Se puede volver a agregar.']);
    }

    /** @return array<string, mixed> */
    private function forma(ProductBusiness $pb): array
    {
        return [
            'products_id' => (int) $pb->product_id,
            'name' => $pb->product?->name,
            'price' => (float) $pb->price,
            'sale_unit' => $pb->sale_unit ?? 'unidad',
            'amount' => (int) $pb->amount,
            'stock_weight' => (float) $pb->stock_weight,
            'sin_precio' => (float) $pb->price <= 0,
            'producto_activo' => (int) ($pb->product?->getRawOriginal('status') ?? 1) === 1,
        ];
    }

    /** @param \Closure(): JsonResponse $hacer */
    private function seguro(\Closure $hacer): JsonResponse
    {
        try {
            return $hacer();
        } catch (UnidadQueNoCambia|CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    private function oferta(int $id, int $producto): ProductBusiness
    {
        $this->existe($id);
        $oferta = ProductBusiness::with('product:id,name,status')
            ->where('business_id', $id)->where('product_id', $producto)->where('is_active', true)->first();
        abort_unless($oferta instanceof ProductBusiness, 404, 'Esa tienda no vende ese producto.');

        return $oferta;
    }

    private function existe(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'Negocio no encontrado.');
    }
}
