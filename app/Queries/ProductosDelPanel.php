<?php

declare(strict_types=1);

namespace App\Queries;

use App\Support\ListadoPaginado;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

// El catálogo del panel como ofertas (una fila por tienda), con las claves de MySQL del panel.
class ProductosDelPanel
{
    // El precio y el saldo de la libra se guardan en gramos; el panel los sigue viendo por libra.
    private const FACTOR = "(CASE WHEN pb.display_unit = 'lb' THEN 500 ELSE 1 END)";

    private const UNIDAD = "(CASE WHEN pb.id IS NULL THEN NULL WHEN pb.display_unit = 'lb' THEN 'libra'"
        ." WHEN pb.sale_unit = 'unit' THEN 'unidad' WHEN pb.sale_unit = 'g' THEN 'gramo'"
        ." WHEN pb.sale_unit IN ('l', 'ml') THEN 'litro' ELSE pb.sale_unit END)";

    private const ORIGEN = "(CASE p.source WHEN 'business' THEN 'tendero' WHEN 'staff' THEN 'equipo'"
        ." WHEN 'automatic' THEN 'automatico' WHEN 'import' THEN 'excel' WHEN 'migration' THEN 'migracion'"
        .' ELSE p.source END)';

    public function listado(?string $categoria = null, ?int $negocio = null, bool $nuevosDeTenderos = false, bool $agotados = false): Builder
    {
        $q = DB::table('products as p')
            ->leftJoin('business_products as pb', fn ($j) => $j->on('pb.product_id', '=', 'p.id')->where('pb.is_active', true))
            ->leftJoin('v_inventory_availability as disp', 'disp.business_product_id', '=', 'pb.id')
            ->leftJoin('businesses as b', 'b.id', '=', 'pb.business_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->select([
                'p.id as products_id', 'p.name', 'p.description', 'p.image', 'p.status as state',
                DB::raw(self::ORIGEN.' as origen'), 'p.barcode', 'p.brand', 'p.category_id',
                DB::raw('CAST(p.is_in_global_catalog AS integer) as en_catalogo_general'),
                'p.owner_business_id as busines_id_propietario', 'p.reviewed_at as revisado_at', 'p.created_at',
                'pb.id as busines_products_id', DB::raw('ROUND(pb.price * '.self::FACTOR.', 2) as price'),
                DB::raw("CASE WHEN pb.id IS NULL THEN NULL WHEN pb.sale_unit = 'unit'"
                    .' THEN CAST(FLOOR(COALESCE(disp.sellable_available, 0)) AS integer) ELSE 0 END as amount'),
                'pb.qualification',
                DB::raw(self::UNIDAD.' as sale_unit'),
                DB::raw("CASE WHEN pb.id IS NULL OR pb.sale_unit = 'unit' THEN 0"
                    .' ELSE ROUND(COALESCE(disp.sellable_available, 0) / '.self::FACTOR.', 3) END as stock_weight'),
                'b.id as busines_id', 'b.name as business_name', 'c.name as category_name',
                // Lo pesado cuenta 1 por línea, como el `amount` de antes; los borradores de la pasarela no.
                DB::raw("(SELECT CAST(COALESCE(SUM(CASE WHEN si.sale_unit = 'unit' THEN si.quantity ELSE 1 END), 0) AS bigint)"
                    ." FROM sale_items si JOIN sales s ON s.id = si.sale_id WHERE si.product_id = p.id AND s.status <> 'draft') as sold"),
            ]);

        if ($categoria) {
            $q->where('c.name', $categoria);
        }

        if ($nuevosDeTenderos) {
            $q->where('p.source', 'business')
                ->whereNull('p.reviewed_at')
                ->where(fn ($w) => $w
                    ->whereNull('p.owner_business_id')
                    ->orWhereColumn('pb.business_id', 'p.owner_business_id'));
        }

        if ($negocio) {
            $q->where('b.id', $negocio);
        }

        // Mismo criterio que la cifra «Agotados» del resumen, para que tocarla muestre esas filas.
        if ($agotados) {
            $q->whereNotNull('pb.id')->whereRaw('COALESCE(disp.sellable_available, 0) <= 0');
        }

        return $q;
    }

    // Precio por unidad V3 por saldo en unidades V3: el valor del inventario no depende de la libra.
    /** @return array{total: int, inventario: float, agotados: int, sinImagen: int} */
    public function resumen(Builder $q): array
    {
        $r = ListadoPaginado::soloAgregados($q, "
            COUNT(*) as total,
            COALESCE(SUM(pb.price * COALESCE(disp.sellable_available, 0)), 0) as inventario,
            SUM(CASE WHEN pb.id IS NOT NULL AND COALESCE(disp.sellable_available, 0) <= 0 THEN 1 ELSE 0 END) as agotados,
            SUM(CASE WHEN p.image IS NULL OR p.image = '' THEN 1 ELSE 0 END) as sin_imagen
        ");

        return [
            'total' => (int) ($r->total ?? 0),
            'inventario' => round((float) ($r->inventario ?? 0), 2),
            'agotados' => (int) ($r->agotados ?? 0),
            'sinImagen' => (int) ($r->sin_imagen ?? 0),
        ];
    }

    /** @return Collection<int, stdClass> */
    public function porCategoria(): Collection
    {
        return DB::table('products as p')
            ->leftJoin('business_products as pb', fn ($j) => $j->on('pb.product_id', '=', 'p.id')->where('pb.is_active', true))
            ->leftJoin('v_inventory_availability as disp', 'disp.business_product_id', '=', 'pb.id')
            ->join('categories as c', 'c.id', '=', 'p.category_id')
            ->groupBy('c.id', 'c.name')
            ->orderByDesc(DB::raw('COUNT(*)'))
            ->get([
                DB::raw('c.name as name'),
                DB::raw('COUNT(*) as items'),
                DB::raw('SUM(CASE WHEN pb.id IS NOT NULL AND COALESCE(disp.sellable_available, 0) = 0 THEN 1 ELSE 0 END) as agotados'),
                DB::raw('COALESCE(SUM(pb.price * COALESCE(disp.sellable_available, 0)), 0) as valor'),
            ]);
    }

    public function pendientesDeTenderos(): int
    {
        return DB::table('products')
            ->where('source', 'business')
            ->whereNull('reviewed_at')
            ->count();
    }

    // La fila de `products` con los nombres de MySQL: el panel la pinta tal cual.
    public function ficha(int|string $id): ?object
    {
        return DB::table('products as p')->where('p.id', $id)->first([
            'p.id as products_id', 'p.name', 'p.barcode', 'p.description', 'p.brand', 'p.category_id',
            'p.image', 'p.status as state', 'p.created_at', 'p.updated_at', DB::raw(self::ORIGEN.' as origen'),
            'p.group_id', 'p.variant as variante', 'p.content', 'p.presentation',
            DB::raw('CAST(p.requires_refrigeration AS integer) as requiere_frio'),
            'p.owner_business_id as busines_id_propietario',
            DB::raw('CAST(p.is_in_global_catalog AS integer) as en_catalogo_general'),
            'p.reviewed_at as revisado_at',
        ]);
    }

    // Lo que el panel puede ordenar, con su columna real (el saldo sale de la vista).
    /** @return array<string, string> */
    public static function ordenables(): array
    {
        return [
            'name' => 'p.name',
            'price' => 'pb.price',
            'amount' => 'disp.sellable_available',
            'business_name' => 'b.name',
            'category_name' => 'c.name',
        ];
    }
}
