<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Product\Product;
use App\Models\Product\ProductBusiness;
use App\Services\Inventario\InventarioV3;
use App\Support\UnidadDeVenta;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

// La frontera entre el catálogo de la plataforma (`products`) y la oferta de cada tienda.
class CatalogoDeProductos
{
    public function __construct(
        private FuenteExternaDeProductos $fuente,
        private InventarioV3 $inventario,
    ) {}

    // Lo de su oficio, lo que no tiene categoría y las categorías sin tipo: nadie se queda en blanco.
    /** @param Builder<Product> $consulta */
    private function soloDeSuOficio(Builder $consulta, int $businessId): void
    {
        $tipo = DB::table('businesses')->where('id', $businessId)->value('business_category_id');

        if (! $tipo) {
            return;
        }

        $consulta->where(fn ($q) => $q
            ->whereNull('products.category_id')
            ->orWhereExists(fn ($e) => $e
                ->selectRaw('1')
                ->from('category_business_categories as cb')
                ->whereColumn('cb.category_id', 'products.category_id')
                ->where('cb.business_category_id', $tipo),
            )
            ->orWhereNotExists(fn ($e) => $e
                ->selectRaw('1')
                ->from('category_business_categories as cb2')
                ->whereColumn('cb2.category_id', 'products.category_id'),
            ),
        );
    }

    /** @return list<array<string, mixed>> */
    public function buscar(string $texto, int $businessId, int $limite = 25): array
    {
        $texto = trim($texto);

        // Lo propio de otra tienda no sale hasta que el equipo lo pase al catálogo general.
        $consulta = Product::query()
            ->with(['category', 'group'])
            ->where('status', 1)
            ->where(fn ($q) => $q->where('is_in_global_catalog', true)->orWhere('owner_business_id', $businessId));

        $this->soloDeSuOficio($consulta, $businessId);

        if ($texto !== '') {
            $patron = '%'.addcslashes($texto, '%_\\').'%';
            // El código de barras va exacto: por trozos cualquier código con «77» coincidiría.
            $consulta->where(fn ($q) => $q->where('name', 'ilike', $patron)
                ->orWhere('brand', 'ilike', $patron)
                ->orWhere('barcode', $texto));
        }

        $productos = $consulta->orderBy('name')->limit($limite)->get();
        $yaLosTiene = $this->ofrecidos($businessId, $productos->pluck('id')->all());

        return $productos
            ->map(fn (Product $p) => $this->comoFicha($p, in_array((int) $p->id, $yaLosTiene, true)))
            ->values()
            ->all();
    }

    // Lo que no está se pregunta afuera y vuelve como borrador: nada se crea sin que el dueño confirme.
    /** @return array<string, mixed>|null */
    public function porCodigo(string $barcode, int $businessId): ?array
    {
        $barcode = (string) preg_replace('/\D/', '', $barcode);

        if ($barcode === '') {
            return null;
        }

        $producto = Product::with(['category', 'group'])->where('barcode', $barcode)->first();

        if ($producto) {
            return $this->comoFicha($producto, $this->ofrecidos($businessId, [$producto->id]) !== []);
        }

        $borrador = $this->fuente->buscar($barcode);

        if (! $borrador) {
            return null;
        }

        return [
            'products_id' => null,
            'barcode' => $barcode,
            'name' => $borrador['name'],
            'brand' => $borrador['brand'],
            'image' => $borrador['image'],
            'description' => null,
            'category' => null,
            'ya_lo_tienes' => false,
            'es_borrador' => true,
            'fuente' => $borrador['fuente'],
        ];
    }

    // Entra directo (sin cola): lo de una tienda solo lo ve ella hasta que el equipo lo revise.
    /** @param array<string, mixed> $datos */
    public function proponer(array $datos, string $origen = 'tendero', ?int $negocio = null): Product
    {
        $barcode = isset($datos['barcode']) ? (string) preg_replace('/\D/', '', (string) $datos['barcode']) : null;
        $barcode = $barcode === '' ? null : $barcode;

        if ($barcode !== null && ($existente = Product::where('barcode', $barcode)->first())) {
            return $existente;
        }

        return Product::create([
            'name' => trim((string) $datos['name']),
            'barcode' => $barcode,
            'brand' => isset($datos['brand']) ? trim((string) $datos['brand']) : null,
            'description' => $datos['description'] ?? null,
            'category_id' => $datos['category_id'] ?? null,
            'image' => $datos['image'] ?? null,
            'status' => 1,
            'origen' => $origen,
            'owner_business_id' => $negocio,
            'is_in_global_catalog' => $negocio === null,
        ]);
    }

    // Producto propio y oferta en una transacción: uno creado sin oferta nadie lo vería ni vendería.
    /** @param array<string, mixed> $datos */
    public function crearPropio(int $negocio, array $datos, ?int $autor = null): ProductBusiness
    {
        return DB::transaction(function () use ($negocio, $datos, $autor) {
            $producto = Product::create([
                'name' => trim((string) $datos['name']),
                'status' => 1,
                'origen' => 'tendero',
                'owner_business_id' => $negocio,
                'is_in_global_catalog' => false,
            ]);

            $unidad = $datos['sale_unit'] ?? UnidadDeVenta::UNIDAD;

            return $this->agregarATienda(
                $negocio,
                (int) $producto->id,
                (float) $datos['price'],
                (float) ($datos['amount'] ?? 0),
                array_filter([
                    'sale_unit' => $unidad,
                    'por_valor' => UnidadDeVenta::esPeso($unidad) && ! empty($datos['por_valor']),
                    'costo' => isset($datos['costo']) ? (float) $datos['costo'] : null,
                ], fn ($v) => $v !== null),
                $autor,
            );
        });
    }

    // Poner (o corregir) un producto en una tienda; `$cantidad` nulo no pisa el conteo que ya hay.
    /** @param array<string, mixed> $comoSeVende claves de la API (sale_unit, min_qty, costo, expiration_date…) */
    public function agregarATienda(
        int $businessId,
        int $productId,
        ?float $precio,
        ?float $cantidad = null,
        array $comoSeVende = [],
        ?int $autor = null,
    ): ProductBusiness {
        return DB::transaction(function () use ($businessId, $productId, $precio, $cantidad, $comoSeVende, $autor) {
            $oferta = ProductBusiness::firstOrNew(['business_id' => $businessId, 'product_id' => $productId]);
            $nueva = ! $oferta->exists || ! $oferta->is_active;

            $oferta->fill($this->columnasDeLaOferta($oferta, $precio, $comoSeVende) + ['is_active' => true])->save();

            if (array_key_exists('expiration_date', $comoSeVende)) {
                $this->inventario->fijarVencimiento($oferta, $comoSeVende['expiration_date'], $autor);
            }

            if ($cantidad !== null) {
                $nueva
                    ? $this->inventario->abrir($oferta, $cantidad, $autor)
                    : $this->inventario->ajustarA($oferta, $cantidad, $autor);
            }

            return $oferta->fresh() ?? $oferta;
        });
    }

    // De la API a las columnas V3: unidad, porciones, precio y costo, todo por la unidad que se guarda.
    /**
     * @param  array<string, mixed>  $api
     * @return array<string, mixed>
     */
    public function columnasDeLaOferta(ProductBusiness $oferta, ?float $precio, array $api): array
    {
        $antes = $oferta->exists ? $oferta->sale_unit : null;
        $unidad = isset($api['sale_unit']) && UnidadDeVenta::valida($api['sale_unit']) ? $api['sale_unit'] : $antes;
        $unidad ??= UnidadDeVenta::UNIDAD;
        $v3 = UnidadDeVenta::aLaV3($unidad);
        $cambia = $oferta->exists && $v3['sale_unit'] !== $oferta->unidadEnLaV3();

        // Las existencias no se convierten entre medidas: sale el saldo viejo y la tienda carga el nuevo.
        if ($cambia) {
            $this->inventario->vaciarParaCambiarDeUnidad($oferta);
        }

        $factor = UnidadDeVenta::factor($v3['display_unit']);
        $columnas = $v3;

        if ($precio !== null) {
            $columnas['price'] = round($precio / $factor, 4);
        } elseif ($oferta->exists && $unidad !== $antes) {
            $columnas['price'] = round((float) $oferta->price / $factor, 4);
        } elseif (! $oferta->exists) {
            $columnas['price'] = 0;
        }

        $unidadNueva = $unidad !== $antes;
        $min = $api['min_qty'] ?? null;
        $paso = $api['step_qty'] ?? null;

        if ($min !== null || $unidadNueva) {
            $columnas['min_qty'] = $min !== null ? round((float) $min * $factor, 3) : null;
        }

        if ($paso !== null || $unidadNueva) {
            $columnas['step_qty'] = $paso !== null ? round((float) $paso * $factor, 3) : null;
        }

        // ADR-004: la porción mínima de la libra es media libra (250 g), como hoy ofrece la app.
        if ($v3['display_unit'] === 'lb') {
            $guardado = $columnas['min_qty'] ?? ($unidadNueva ? null : (float) $oferta->getRawOriginal('min_qty'));
            $columnas['min_qty'] = max(UnidadDeVenta::PORCION_MINIMA_DE_LA_LIBRA, (float) $guardado);
        }

        if (array_key_exists('por_valor', $api)) {
            $columnas['allows_value_based_sale'] = UnidadDeVenta::esPeso($unidad) && (bool) $api['por_valor'];
        }

        if (array_key_exists('costo', $api)) {
            $columnas['unit_cost'] = $api['costo'] === null ? null : round((float) $api['costo'] / $factor, 4);
            $columnas += $oferta->promedioDesdeElCostoManual($columnas['unit_cost']);
        } elseif ($oferta->exists && $unidadNueva && $oferta->costo !== null) {
            $columnas['unit_cost'] = round($oferta->costo / $factor, 4);
        }

        // Con otra unidad el promedio viejo (por gramo o por unidad) ya no dice nada.
        if ($oferta->exists && $unidadNueva && ! array_key_exists('avg_cost', $columnas)) {
            $columnas['avg_cost'] = $columnas['unit_cost'] ?? null;
        }

        if (array_key_exists('category_id', $api)) {
            $columnas['category_id'] = $api['category_id'];
        }

        return $columnas;
    }

    // Lo que viaja al copiar el surtido: el panel lo explica con estas mismas palabras.
    public const SE_COPIA = ['productos', 'precio', 'cómo se vende', 'mínimo para «se está acabando»'];

    // No viajan existencias, lotes, costos ni la categoría propia: son de cada tienda.
    public const NO_SE_COPIA = ['existencias', 'lotes', 'costos', 'categorías propias'];

    // Solo lo que aún no vende; uno retirado vuelve con lo de la otra. Quién puede: `copiablesPara`.
    /** @return array{copiados: int, ya_tenia: int} */
    public function copiarDe(int $destino, int $origen): array
    {
        if ($destino === $origen) {
            return ['copiados' => 0, 'ya_tenia' => 0];
        }

        $suyos = $this->ofrecidos($destino);

        // Lo propio de la otra tienda no se copia: la V3 no deja ofrecer un producto privado ajeno.
        $delOtro = ProductBusiness::query()->withoutEagerLoads()
            ->join('products as p', 'p.id', '=', 'business_products.product_id')
            ->where('business_products.business_id', $origen)
            ->where('business_products.is_active', true)
            ->where(fn ($q) => $q->whereNull('p.owner_business_id')->orWhere('p.owner_business_id', $destino))
            ->select('business_products.*')
            ->get()
            ->keyBy('product_id');

        $nuevos = $delOtro->reject(fn (ProductBusiness $o) => in_array((int) $o->product_id, $suyos, true));
        $moneda = DB::table('businesses')->where('id', $destino)->value('currency');

        DB::transaction(function () use ($nuevos, $destino, $moneda) {
            foreach ($nuevos as $oferta) {
                $this->copiarOferta($oferta, $destino, $moneda);
            }
        });

        return ['copiados' => $nuevos->count(), 'ya_tenia' => $delOtro->count() - $nuevos->count()];
    }

    private function copiarOferta(ProductBusiness $oferta, int $destino, mixed $moneda): void
    {
        $columnas = [
            'price' => $oferta->getRawOriginal('price'),
            'sale_unit' => $oferta->unidadEnLaV3(),
            'display_unit' => $oferta->display_unit,
            'min_qty' => $oferta->getRawOriginal('min_qty'),
            'step_qty' => $oferta->getRawOriginal('step_qty'),
            'allows_value_based_sale' => $oferta->allows_value_based_sale,
            'min_stock' => $oferta->getRawOriginal('min_stock'),
            'is_active' => true,
            'updated_at' => now(),
        ];
        $retirada = DB::table('business_products')->where('business_id', $destino)
            ->where('product_id', $oferta->product_id)->first(['id', 'sale_unit', 'display_unit']);

        if ($retirada === null) {
            DB::table('business_products')->insert($columnas + [
                'business_id' => $destino, 'product_id' => $oferta->product_id, 'currency' => $moneda, 'created_at' => now(),
            ]);

            return;
        }

        // Con saldo en otra unidad no se cambia la medida: precio y porciones dirían otra cosa.
        $otraUnidad = $retirada->sale_unit !== $columnas['sale_unit'] || $retirada->display_unit !== $columnas['display_unit'];
        $conSaldo = DB::table('inventory_stocks')->where('business_product_id', $retirada->id)->exists();

        DB::table('business_products')->where('id', $retirada->id)->update($otraUnidad && $conSaldo
            ? ['is_active' => true, 'min_stock' => $columnas['min_stock'], 'updated_at' => now()]
            : $columnas);
    }

    // Las tiendas de las que puede copiar: del mismo dueño y del mismo tipo de negocio.
    /** @return list<array{busines_id: int, name: string, productos: int}> */
    public function tiendasParaCopiar(int $businessId, int $usuario): array
    {
        $ids = $this->copiablesPara($businessId, $usuario);

        if ($ids === []) {
            return [];
        }

        return DB::table('businesses as b')
            ->join('business_products as pb', 'pb.business_id', '=', 'b.id')
            ->whereIn('b.id', $ids)
            ->where('pb.is_active', true)
            ->groupBy('b.id', 'b.name')
            ->select('b.id', 'b.name', DB::raw('COUNT(pb.product_id) as productos'))
            ->orderByDesc('productos')
            ->get()
            ->map(fn ($r) => [
                'busines_id' => (int) $r->id,
                'name' => (string) $r->name,
                'productos' => (int) $r->productos,
            ])
            ->all();
    }

    // Copiar entre dueños regalaba el surtido y los precios de la competencia; entre tipos, ruido.
    /** @return list<int> */
    public function copiablesPara(int $businessId, int $usuario): array
    {
        $tipo = DB::table('businesses')->where('id', $businessId)->value('business_category_id');

        return app(NegocioDelUsuario::class)->negociosDe($usuario)
            ->filter(fn ($b) => (int) $b->id !== $businessId
                && $tipo !== null && (int) $b->getRawOriginal('business_category_id') === (int) $tipo)
            ->map(fn ($b) => (int) $b->id)
            ->values()
            ->all();
    }

    // Los productos que la tienda ofrece hoy: las ofertas retiradas no cuentan.
    /**
     * @param  list<int|string>|null  $entre
     * @return list<int>
     */
    public function ofrecidos(int $businessId, ?array $entre = null): array
    {
        return DB::table('business_products')
            ->where('business_id', $businessId)
            ->where('is_active', true)
            ->when($entre !== null, fn ($q) => $q->whereIn('product_id', $entre))
            ->pluck('product_id')
            ->map(fn ($i) => (int) $i)
            ->all();
    }

    /** @return array<string, mixed> */
    private function comoFicha(Product $p, bool $loTiene): array
    {
        return [
            'products_id' => (int) $p->id,
            'barcode' => $p->barcode,
            'name' => $p->name,
            'brand' => $p->brand,
            'description' => $p->description,
            'image' => $p->image,
            // La presentación es lo que distingue siete «salsa de tomate» casi iguales al elegir.
            'variante' => $p->variant,
            'group' => $p->group ? [
                'group_id' => (int) $p->group->id,
                'name' => $p->group->name,
            ] : null,
            'category' => $p->category ? [
                'category_id' => (int) $p->category->id,
                'name' => $p->category->name,
            ] : null,
            'ya_lo_tienes' => $loTiene,
            'es_borrador' => false,
        ];
    }
}
