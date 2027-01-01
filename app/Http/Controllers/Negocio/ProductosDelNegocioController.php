<?php

declare(strict_types=1);

namespace App\Http\Controllers\Negocio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\ActualizarProductoRequest;
use App\Http\Requests\Negocio\AgregarProductoRequest;
use App\Http\Requests\Negocio\CopiarSurtidoRequest;
use App\Http\Requests\Negocio\CrearVarianteRequest;
use App\Http\Requests\Negocio\PreciosEnLoteRequest;
use App\Http\Resources\Producto\ProductoDeLaTiendaResource;
use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Models\Product\ProductGroup;
use App\Services\CatalogoDeProductos;
use App\Services\Inventario\CantidadInvalida;
use App\Services\Inventario\InventarioV3;
use App\Services\Inventario\SinExistencias;
use App\Services\Inventario\UnidadQueNoCambia;
use App\Support\CategoriaDelNegocio;
use App\Support\PaginaOpcional;
use App\Support\ProductTypeSchema;
use App\Support\UnidadDeVenta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

// Precio y existencias son de la tienda; nombre, categoría y estado solo si nadie más lo vende.
class ProductosDelNegocioController extends Controller
{
    public function __construct(
        private CatalogoDeProductos $catalogo,
        private InventarioV3 $inventario,
    ) {}

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    private function vecesVendido(array $productIds): array
    {
        if (! $productIds) {
            return [];
        }

        return DB::table('business_products')
            ->whereIn('product_id', $productIds)
            ->where('is_active', true)
            ->groupBy('product_id')
            ->pluck(DB::raw('COUNT(*) as negocios'), 'product_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    private function oferta(int $businessId, int $productId): ?ProductBusiness
    {
        return ProductBusiness::where('business_id', $businessId)
            ->where('product_id', $productId)
            ->where('is_active', true)
            ->first();
    }

    private function otrasTiendas(int $businessId, int $productId): int
    {
        return DB::table('business_products')
            ->where('product_id', $productId)
            ->where('business_id', '!=', $businessId)
            ->where('is_active', true)
            ->count();
    }

    public function index(Request $request): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $tipo = (int) ($request->attributes->get('negocio')->type ?? 0);
        $relacion = ProductTypeSchema::relation($tipo);

        $consulta = ProductBusiness::with(array_filter([
            'product.category',
            'product.group',
            $relacion ? "product.{$relacion}" : null,
        ]))
            ->where('business_id', $businessId)
            ->where('is_active', true);

        $meta = null;
        if (PaginaOpcional::pideTanda($request)) {
            // Por nombre en la base, como el orden de abajo; solo las que tienen producto, como el filtro.
            $consulta->whereHas('product')->orderBy(Product::select('name')->whereColumn('products.id', 'business_products.product_id'))
                ->orderBy('business_products.id');
            $meta = PaginaOpcional::metaDePagina(PaginaOpcional::numero($request), PaginaOpcional::tamano($request),
                (clone $consulta)->toBase()->getCountForPagination());
            $consulta->forPage($meta['page'], $meta['per_page']);
        }
        $filas = $consulta->get();

        $compartidos = $this->vecesVendido($filas->pluck('product_id')->map(fn ($i) => (int) $i)->all());
        CategoriaDelNegocio::precargar($filas->map(fn (ProductBusiness $pb) => $pb->category_id ?: $pb->product?->category_id));

        $productos = $filas
            ->filter(fn (ProductBusiness $pb) => $pb->product !== null)
            ->map(fn (ProductBusiness $pb) => (new ProductoDeLaTiendaResource(
                $pb,
                otrasTiendas: max(0, ($compartidos[$pb->product_id] ?? 1) - 1),
                tipoDeNegocio: $tipo ?: null,
            ))->resolve())
            ->when($meta === null, fn ($c) => $c->sortBy('name'))
            ->values();

        return response()->json($meta === null ? ['data' => $productos] : ['data' => $productos, 'meta' => $meta]);
    }

    // Otra presentación de algo que solo vende este negocio; lo compartido lo agrupa el equipo.
    public function crearVariante(CrearVarianteRequest $request, int $id): JsonResponse
    {
        $datos = $request->validated();
        $businessId = (int) $request->attributes->get('busines_id');
        $tipo = (int) ($request->attributes->get('negocio')->type ?? 0);
        $pb = $this->oferta($businessId, $id);

        if (! $pb) {
            return response()->json(['message' => 'Ese producto no es de tu negocio.'], 404);
        }

        if ($this->otrasTiendas($businessId, $id) > 0) {
            return response()->json([
                'message' => 'Otros negocios venden este mismo producto: sus presentaciones las arma el equipo en el catálogo general.',
            ], 422);
        }

        $producto = Product::with(array_filter(['group', ProductTypeSchema::relation($tipo)]))->findOrFail($id);
        $etiqueta = trim($datos['variante']);

        $repetida = $producto->group_id && Product::where('group_id', $producto->group_id)
            ->whereRaw('LOWER(variant) = ?', [mb_strtolower($etiqueta)])
            ->exists();

        if ($repetida) {
            return response()->json([
                'message' => "Ya tienes una presentación «{$etiqueta}».",
                'errors' => ['variante' => ["Ya tienes una presentación «{$etiqueta}»."]],
            ], 422);
        }

        $autor = $request->user()?->getKey();

        $nueva = DB::transaction(function () use ($producto, $pb, $datos, $etiqueta, $businessId, $tipo, $autor) {
            if (! $producto->group_id) {
                $grupo = ProductGroup::create([
                    'name' => $producto->name,
                    'brand' => $producto->brand,
                    'category_id' => $producto->category_id,
                    'image' => $producto->image,
                    'description' => $producto->description,
                    'origen' => 'tendero',
                ]);
                $producto->fill([
                    'group_id' => $grupo->id,
                    'variante' => trim((string) ($datos['variante_actual'] ?? '')) ?: 'Normal',
                ])->save();
            }

            $grupoNombre = ProductGroup::whereKey($producto->group_id)->value('name') ?? $producto->name;

            $copia = Product::create([
                'name' => "{$grupoNombre} {$etiqueta}",
                'description' => $producto->description,
                'brand' => $producto->brand,
                'category_id' => $producto->category_id,
                'image' => $producto->image,
                'content' => $producto->content,
                'presentation' => $producto->presentation,
                'requiere_frio' => (bool) $producto->requiere_frio,
                'status' => 1,
                'origen' => 'tendero',
                'owner_business_id' => $businessId,
                'is_in_global_catalog' => false,
                'group_id' => $producto->group_id,
                'variante' => $etiqueta,
            ]);

            // La porción familiar tiene los mismos alérgenos que la personal.
            $relacion = ProductTypeSchema::relation($tipo);
            $modelo = ProductTypeSchema::model($tipo);
            if ($relacion && $modelo && $producto->{$relacion}) {
                $modelo::create(array_merge(
                    $producto->{$relacion}->only(ProductTypeSchema::fieldNames($tipo)),
                    ['product_id' => $copia->id],
                ));
            }

            $mide = UnidadDeVenta::esPeso($pb->sale_unit);

            return $this->catalogo->agregarATienda(
                $businessId,
                (int) $copia->id,
                (float) $datos['price'],
                (float) ($datos['amount'] ?? ($mide ? $pb->stock_weight : $pb->amount)),
                [
                    'sale_unit' => $pb->sale_unit,
                    'por_valor' => (bool) $pb->por_valor,
                    'min_qty' => $pb->min_qty,
                    'step_qty' => $pb->step_qty,
                    'category_id' => $pb->category_id,
                ],
                $autor,
            );
        });

        return response()->json([
            'message' => "Listo: «{$etiqueta}» ya se puede pedir.",
            'data' => ['products_id' => (int) $nueva->product_id],
        ], 201);
    }

    // Solo se tocan los grupos que armó el negocio; uno que queda con un solo miembro se deshace.
    /** @param array<string, mixed> $datos */
    private function ajustarGrupo(int $id, array $datos): void
    {
        $producto = Product::find($id);
        if (! $producto?->group_id) {
            return;
        }

        $grupo = ProductGroup::find($producto->group_id);
        if (! $grupo || $grupo->origen !== 'tendero') {
            return;
        }

        if (! empty($datos['grupo'])) {
            $grupo->fill(['name' => trim($datos['grupo'])])->save();
        }

        if (! empty($datos['sin_grupo'])) {
            $producto->fill(['group_id' => null, 'variante' => null])->save();

            $quedan = Product::where('group_id', $grupo->id)->get();
            if ($quedan->count() <= 1) {
                foreach ($quedan as $ultimo) {
                    $ultimo->fill(['group_id' => null, 'variante' => null])->save();
                }
                $grupo->delete();
            }
        }
    }

    public function update(ActualizarProductoRequest $request, int $id): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $datos = $request->validated();
        $pb = $this->oferta($businessId, $id);

        // 404 y no 403: confirmar que existe en otra tienda ya diría algo del catálogo del vecino.
        if (! $pb) {
            return response()->json(['message' => 'Ese producto no es de tu negocio.'], 404);
        }

        $otras = $this->otrasTiendas($businessId, $id);
        $tipo = (int) ($request->attributes->get('negocio')->type ?? 0);

        // Cuenta si LLEGARON, no si traen valor: mandar null es borrarlo y «vegano: false» también cuenta.
        $camposDelTipo = $tipo && ProductTypeSchema::has($tipo) ? ProductTypeSchema::fieldNames($tipo) : [];
        $comunes = array_intersect_key($datos, array_flip(ProductTypeSchema::camposComunes()));
        $delTipo = array_intersect_key($datos, array_flip($camposDelTipo));

        // «A la venta» igual al de ahora no cambia nada: la ficha vieja lo manda siempre y se rechazaba.
        $mismoEstado = array_key_exists('state', $datos) && $datos['state'] !== null
            && (bool) $datos['state'] === (bool) Product::whereKey($id)->value('status');
        $tocaCompartido = array_merge(
            array_intersect(
                array_keys(array_filter($datos, fn ($v, $k) => $v !== null && ! ($k === 'state' && $mismoEstado), ARRAY_FILTER_USE_BOTH)),
                ['name', 'description', 'category_id', 'state', 'variante', 'grupo', 'sin_grupo'],
            ),
            array_keys($comunes),
            array_keys($delTipo),
        );

        if ($otras > 0 && $tocaCompartido) {
            return response()->json([
                'message' => ($otras === 1
                    ? 'Otro negocio vende este mismo producto'
                    : "Otros {$otras} negocios venden este mismo producto")
                    .', así que su nombre, su categoría y su disponibilidad son de todas y no se cambian desde acá. '
                    .'El precio y las existencias sí son tuyos: para dejar de ofrecerlo, pon las existencias en cero.',
            ], 422);
        }

        $autor = $request->user()?->getKey();

        try {
            DB::transaction(function () use ($datos, $pb, $id, $otras, $comunes, $delTipo, $tipo, $autor) {
                $this->guardarLoDeLaTienda($pb, $datos, $autor);

                if ($otras > 0) {
                    return;
                }

                $delProducto = array_merge(array_filter([
                    'name' => $datos['name'] ?? null,
                    'description' => $datos['description'] ?? null,
                    'category_id' => $datos['category_id'] ?? null,
                    'state' => $datos['state'] ?? null,
                    'variante' => isset($datos['variante']) ? trim($datos['variante']) : null,
                ], fn ($v) => $v !== null), $comunes);

                // Por la instancia y no con update() masivo: así el cambio de nombre queda auditado.
                if ($delProducto) {
                    Product::find($id)?->fill($delProducto)->save();
                }

                $modelo = $tipo ? ProductTypeSchema::model($tipo) : null;

                if ($delTipo && $modelo) {
                    $modelo::updateOrCreate(['product_id' => $id], $delTipo);
                }

                $this->ajustarGrupo($id, $datos);
            });
        } catch (UnidadQueNoCambia|CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => 'Producto actualizado.']);
    }

    // `null` es «no lo mandaste»: no se pisa lo que hubiera, igual que antes.
    /** @param array<string, mixed> $datos */
    private function guardarLoDeLaTienda(ProductBusiness $pb, array $datos, ?int $autor): void
    {
        $api = array_filter([
            'sale_unit' => $datos['sale_unit'] ?? null,
            'min_qty' => $datos['min_qty'] ?? null,
            'step_qty' => $datos['step_qty'] ?? null,
            'por_valor' => isset($datos['por_valor']) ? (bool) $datos['por_valor'] : null,
            'costo' => $datos['costo'] ?? null,
        ], fn ($v) => $v !== null);
        $precio = isset($datos['price']) ? (float) $datos['price'] : null;

        if ($precio !== null || $api) {
            $pb->fill($this->catalogo->columnasDeLaOferta($pb, $precio, $api))->save();
        }

        if (! empty($datos['expiration_date'])) {
            $this->inventario->fijarVencimiento($pb, (string) $datos['expiration_date'], $autor);
        }

        $cantidad = $pb->unidadEnLaV3() === 'unit'
            ? ($datos['amount'] ?? null)
            : ($datos['stock_weight'] ?? $datos['amount'] ?? null);

        if ($cantidad !== null) {
            // Con el total se compara con lo que hay: si entra un pedido con el editor abierto, no descuadra.
            $this->inventario->ajustarA($pb, (float) $cantidad, $autor, fisico: ! empty($datos['es_el_total']));
        }
    }

    // Se elige del catálogo: entran el producto, el precio y cuántos hay; el texto libre se ignora.
    public function agregar(AgregarProductoRequest $request): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $datos = $request->validated();
        $productId = (int) $datos['products_id'];

        // Lo propio de otra tienda no está en su catálogo (y la V3 tampoco dejaría ofrecerlo).
        $visible = Product::whereKey($productId)
            ->where(fn ($q) => $q->whereNull('owner_business_id')->orWhere('owner_business_id', $businessId))
            ->exists();

        if (! $visible) {
            return response()->json(['message' => 'Ese producto no está en el catálogo.'], 404);
        }

        $yaLoTenia = $this->catalogo->ofrecidos($businessId, [$productId]) !== [];
        $mide = UnidadDeVenta::esPeso($datos['sale_unit'] ?? null);

        try {
            $this->catalogo->agregarATienda(
                $businessId,
                $productId,
                (float) $datos['price'],
                (float) ($mide ? ($datos['stock_weight'] ?? $datos['amount']) : $datos['amount']),
                array_filter([
                    'sale_unit' => $datos['sale_unit'] ?? null,
                    'min_qty' => $datos['min_qty'] ?? null,
                    'step_qty' => $datos['step_qty'] ?? null,
                    'por_valor' => isset($datos['por_valor']) ? (bool) $datos['por_valor'] : null,
                ], fn ($v) => $v !== null),
                $request->user()?->getKey(),
            );
        } catch (UnidadQueNoCambia|CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => $yaLoTenia
                ? 'Ya lo tenías: se actualizó el precio y las existencias.'
                : 'Producto agregado a tu negocio.',
            'actualizado' => $yaLoTenia,
        ], $yaLoTenia ? 200 : 201);
    }

    // La oferta no se borra: el kardex la referencia. Se retira y deja de verse en todos lados.
    public function quitar(Request $request, int $id): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $pb = $this->oferta($businessId, $id);

        if (! $pb) {
            return response()->json(['message' => 'Ese producto no es de tu negocio.'], 404);
        }

        $pb->fill(['is_active' => false])->save();

        return response()->json(['message' => 'Producto retirado de tu negocio.']);
    }

    // Todos juntos y en una transacción: «subir todo un 5 %» no puede quedar a medias.
    public function precios(PreciosEnLoteRequest $request): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $datos = $request->validated();
        $mios = $this->catalogo->ofrecidos($businessId);
        $autor = $request->user()?->getKey();
        $tocados = 0;
        $ajenos = [];

        try {
            DB::transaction(function () use ($datos, $businessId, $mios, $autor, &$tocados, &$ajenos) {
                foreach ($datos['cambios'] as $c) {
                    $id = (int) $c['products_id'];

                    if (! in_array($id, $mios, true)) {
                        $ajenos[] = $id;

                        continue;
                    }

                    if (! isset($c['price']) && ! isset($c['amount'])) {
                        continue;
                    }

                    $pb = $this->oferta($businessId, $id);

                    if (isset($c['price'])) {
                        $pb->fill($this->catalogo->columnasDeLaOferta($pb, (float) $c['price'], []))->save();
                    }

                    // `amount` solo contaba lo que se vende por unidad, igual que en MySQL.
                    if (isset($c['amount']) && $pb->unidadEnLaV3() === 'unit') {
                        $this->inventario->ajustarA($pb, (float) $c['amount'], $autor);
                    }

                    $tocados++;
                }
            });
        } catch (CantidadInvalida|SinExistencias $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // Los ajenos se informan en vez de tumbar los otros cuatrocientos cambios buenos.
        return response()->json([
            'message' => "Se actualizaron {$tocados} productos.",
            'actualizados' => $tocados,
            'ignorados' => $ajenos,
        ]);
    }

    public function tiendasParaCopiar(Request $request): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');

        return response()->json([
            'data' => $this->catalogo->tiendasParaCopiar($businessId, (int) $request->user()?->getKey()),
        ]);
    }

    // Solo entre negocios del mismo dueño y tipo; qué se copia: `CatalogoDeProductos::SE_COPIA`.
    public function copiar(CopiarSurtidoRequest $request): JsonResponse
    {
        $businessId = (int) $request->attributes->get('busines_id');
        $datos = $request->validated();
        $desde = (int) $datos['desde'];

        if ($desde === $businessId) {
            return response()->json(['message' => 'Esa ya es tu negocio.'], 422);
        }

        if (! in_array($desde, $this->catalogo->copiablesPara($businessId, (int) $request->user()?->getKey()), true)) {
            return response()->json([
                'message' => 'Solo puedes copiar de otro negocio tuyo que sea del mismo tipo que este.',
                'reason' => 'no_copiable',
            ], 422);
        }

        $r = $this->catalogo->copiarDe($businessId, $desde);

        return response()->json([
            'message' => $r['copiados'] === 0
                ? 'No había nada nuevo que copiar.'
                : "Se copiaron {$r['copiados']} productos con su precio y su mínimo. Las existencias no se copian.",
            'copiados' => $r['copiados'],
            'ya_tenia' => $r['ya_tenia'],
        ]);
    }
}
