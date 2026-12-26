<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CatalogoGeneralRequest;
use App\Http\Requests\Admin\CrearProductoDelCatalogoRequest;
use App\Http\Requests\Admin\EstadoDeProductosEnLoteRequest;
use App\Models\Product\Product;
use App\Queries\ProductosDelPanel;
use App\Services\CatalogoDeProductos;
use App\Services\MediaService;
use App\Support\ImagenPrincipalEnLaFila;
use App\Support\ListadoPaginado;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductosApiController extends Controller
{
    use ImagenPrincipalEnLaFila;

    /**
     * El listado del catalogo.
     *
     * LA CONSULTA VIVE EN `App\Queries\ProductosDelPanel`, que es lo que §12
     * pide. Aqui queda lo que si es del controlador: traducir la peticion a
     * filtros, pedirle a `ListadoPaginado` la pagina, pasar las filas por el
     * presentador de imagenes y responder.
     */
    public function products(Request $request, MediaService $medios)
    {
        $catalogo = new ProductosDelPanel;

        $q = $catalogo->listado(
            categoria: trim((string) $request->query('category', '')) ?: null,
            negocio: ((int) $request->query('business_id')) ?: null,
            nuevosDeTenderos: $request->boolean('pendientes'),
            agotados: $request->boolean('agotados'),
        );

        $r = ListadoPaginado::responder(
            $request,
            $q,
            buscables: ['p.name', 'p.description', 'b.name'],
            ordenables: ProductosDelPanel::ordenables(),
            ordenPorDefecto: 'name',
            direccionPorDefecto: 'asc',
            resumen: fn ($f) => $catalogo->resumen($f),
            columnaDelPeriodo: 'p.created_at',
        );

        $r['data'] = $this->conImagenPrincipal(
            collect($r['data']), 'productos', 'products_id', 'image', $medios
        );
        // El contador de la pestaña «Nuevos de tenderos».
        $r['pendientesDeTenderos'] = $catalogo->pendientesDeTenderos();

        return response()->json($r);
    }

    /** El desglose por categoria para el selector de la pantalla. */
    public function productCategories()
    {
        return response()->json((new ProductosDelPanel)->porCategoria());
    }

    /**
     * Alta de producto.
     *
     * El producto vive en `products` y su precio y existencias en
     * `products_business`: si se indica negocio, se crean las dos filas en la
     * misma transacción, porque un producto sin oferta no aparece en ninguna
     * tienda.
     */
    public function storeProduct(CrearProductoDelCatalogoRequest $request)
    {
        $datos = $request->validated();

        $id = DB::transaction(function () use ($datos, $request) {
            // Por el modelo: así nace con su alias, igual que lo que proponen las tiendas.
            $producto = Product::create([
                'name' => $datos['name'],
                'description' => $datos['description'] ?? null,
                'image' => $datos['image'] ?? null,
                'category_id' => $datos['category_id'] ?? null,
                'status' => 1,
                'origen' => 'equipo',
            ]);

            if (! empty($datos['busines_id'])) {
                app(CatalogoDeProductos::class)->agregarATienda(
                    (int) $datos['busines_id'],
                    (int) $producto->id,
                    (float) ($datos['price'] ?? 0),
                    (float) ($datos['amount'] ?? 0),
                    [],
                    $request->user()?->getKey(),
                );
            }

            return (int) $producto->id;
        });

        return response()->json(['message' => 'Producto creado.', 'products_id' => $id], 201);
    }

    public function showProduct($id)
    {
        $producto = (new ProductosDelPanel)->ficha($id);
        abort_if(! $producto, 404, 'El producto no existe.');

        return response()->json($producto);
    }

    public function updateProduct(Request $request, $id)
    {
        abort_if(! DB::table('products')->where('id', $id)->exists(), 404, 'El producto no existe.');

        $datos = $request->validate([
            'name' => 'sometimes|string|max:255',
            'description' => 'sometimes|nullable|string',
            'image' => 'sometimes|nullable|string',
            'state' => 'sometimes|boolean',
            // Lo que el tendero no puso al crearlo rápido: el equipo lo completa.
            'category_id' => 'sometimes|nullable|integer|exists:categories,id',
            'barcode' => 'sometimes|nullable|string|max:20|unique:products,barcode,'.$id.',id',
            'brand' => 'sometimes|nullable|string|max:120',
        ]);

        if ($datos) {
            Product::findOrFail($id)->fill($datos)->save();
        }

        return $this->showProduct($id);
    }

    // Apagar una referencia la saca de todas las tiendas: por eso cada fila deja su auditoría.
    public function estadoEnLote(EstadoDeProductosEnLoteRequest $request)
    {
        $encender = $request->boolean('state');
        $ids = array_values(array_unique($request->ids()));

        $r = DB::transaction(function () use ($ids, $encender) {
            $productos = Product::query()->whereIn('id', $ids)->lockForUpdate()->get()->keyBy('id');
            $aplicados = [];
            $fallidos = [];

            foreach ($ids as $id) {
                $p = $productos->get($id);
                if (! $p) {
                    $fallidos[] = ['id' => $id, 'motivo' => 'El producto no existe.'];
                } elseif ((bool) $p->status === $encender) {
                    $fallidos[] = ['id' => $id, 'motivo' => $encender ? 'Ya estaba activo.' : 'Ya estaba inactivo.'];
                } else {
                    $p->fill(['state' => $encender ? 1 : 0])->save();
                    $aplicados[] = $id;
                }
            }

            return ['aplicados' => $aplicados, 'fallidos' => $fallidos];
        });

        return response()->json([
            'message' => ($encender ? 'Se activaron ' : 'Se desactivaron ').count($r['aplicados']).' de '.count($ids).'.',
            'applied' => count($r['aplicados']),
            'applied_ids' => $r['aplicados'],
            'failed' => $r['fallidos'],
        ]);
    }

    /**
     * POST admin/products/{id}/catalogo-general {general: bool}
     *
     * LA DECISIÓN DEL EQUIPO sobre un producto que creó un tendero: pasarlo
     * al catálogo general --las demás tiendas lo encuentran al buscar-- o
     * dejarlo solo en su tienda. Las dos lo sacan de la bandeja.
     */
    public function catalogoGeneral(CatalogoGeneralRequest $request, $id)
    {
        abort_if(! DB::table('products')->where('id', $id)->exists(), 404, 'El producto no existe.');

        $datos = $request->validated();

        // La V3 no deja un producto general con dueño (CHECK): al pasarlo a todas deja de ser de una.
        DB::table('products')->where('id', $id)->update(array_merge([
            'is_in_global_catalog' => (bool) $datos['general'],
            'reviewed_at' => now(),
            'updated_at' => now(),
        ], $datos['general'] ? ['owner_business_id' => null] : []));

        return $this->showProduct($id);
    }

    /* ==================================================================
       ÓRDENES
       ================================================================== */
}
