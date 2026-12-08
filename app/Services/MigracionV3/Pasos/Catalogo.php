<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Models\Product\CatalogUpload;
use App\Models\Product\Lote;
use App\Models\Product\Product;
use App\Services\MigracionV3\Contexto;
use App\Services\MigracionV3\Transformaciones;

/** Grupos, productos, alias, cargas, ofertas en la unidad del kardex y su lote `unico`. */
final class Catalogo implements Paso
{
    public function nombre(): string
    {
        return 'catalogo';
    }

    public function ejecutar(Contexto $c): int
    {
        $n = $c->insertar('product_groups', array_map(fn ($g) => [
            'id' => $g['group_id'], 'name' => $g['name'], 'brand' => $g['brand'], 'category_id' => $g['category_id'],
            'image' => $g['image'], 'description' => $g['description'], 'source' => $this->origen($g['origen']),
            'created_at' => $c->fecha($g['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($g['updated_at']) ?? $c->momento(),
        ], $c->filas('product_groups')));

        $n += $this->productos($c);

        // El alias «para todas» pasa de 0 a nulo: el 0 no pasa la FK (ADR-004 hecho 12).
        $n += $c->insertar('product_aliases', array_map(fn ($a) => [
            'id' => $a['alias_id'], 'product_id' => $a['products_id'], 'alias' => $a['alias'],
            'business_id' => (int) $a['busines_id'] === 0 ? null : $a['busines_id'], 'source' => $this->origen($a['origen']),
            'created_at' => $c->fecha($a['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($a['updated_at']) ?? $c->momento(),
        ], $c->filas('product_aliases')));

        $n += $c->insertar('catalog_uploads', array_map(fn ($u) => [
            'id' => $u['catalog_upload_id'], 'business_id' => $u['busines_id'], 'user_id' => $u['user_id'],
            'file_path' => $u['archivo'], 'original_filename' => $u['nombre_original'], 'category_id' => $u['category_id'],
            'status' => CatalogUpload::ESTADOS[$u['estado']] ?? $u['estado'], 'row_count' => $u['filas'],
            'created_count' => $u['creados'], 'updated_count' => $u['actualizados'], 'rejected_count' => $u['rechazados'],
            'summary' => $u['resumen'],
            'created_at' => $c->fecha($u['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($u['updated_at']) ?? $c->momento(),
        ], $c->filas('catalog_uploads')));

        return $n + $this->ofertas($c);
    }

    private function productos(Contexto $c): int
    {
        $filas = [];
        foreach ($c->filas('products') as $p) {
            $general = (bool) $p['en_catalogo_general'];
            $dueno = $p['busines_id_propietario'];
            // ADR-004 hecho 7: un producto general no tiene dueño; el origen lo sigue contando.
            if ($general && $dueno !== null) {
                $c->hallazgo('products', $p['products_id'], 'general_con_dueno', 'queda general sin dueño');
                $dueno = null;
            }
            $filas[] = [
                'id' => $p['products_id'], 'group_id' => $p['group_id'], 'name' => $p['name'], 'barcode' => $p['barcode'],
                'variant' => $p['variante'], 'content' => $p['content'], 'presentation' => $p['presentation'],
                'requires_refrigeration' => (bool) $p['requiere_frio'], 'description' => $p['description'],
                'brand' => $p['brand'], 'category_id' => $p['category_id'], 'image' => $p['image'],
                'status' => (int) $p['state'], 'source' => $this->origen($p['origen']), 'owner_business_id' => $dueno,
                'is_in_global_catalog' => $general, 'reviewed_at' => $c->fecha($p['revisado_at']),
                'created_at' => $c->fecha($p['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($p['updated_at']) ?? $c->momento(),
            ];
        }

        return $c->insertar('products', $filas);
    }

    private function ofertas(Contexto $c): int
    {
        $productos = $c->porClave('products', 'products_id');
        $ofertas = [];
        $lotes = [];

        foreach ($c->filas('products_business') as $pb) {
            $dueno = $productos[$pb['products_id']]['busines_id_propietario'] ?? null;
            // El trigger no deja ofrecer el producto privado de otra tienda (ADR-004 hecho 10).
            if ($dueno !== null && (int) $dueno !== (int) $pb['busines_id'] && ! $productos[$pb['products_id']]['en_catalogo_general']) {
                $c->hallazgo('products_business', $pb['busines_products_id'], 'producto_privado_ajeno', 'el producto pasa a no tener dueño');
                $c->db()->table('products')->where('id', $pb['products_id'])->update(['owner_business_id' => null]);
            }

            $ofertas[] = [
                ...Transformaciones::oferta($pb),
                'id' => $pb['busines_products_id'], 'business_id' => $pb['busines_id'], 'product_id' => $pb['products_id'],
                'category_id' => $pb['category_id'], 'allows_value_based_sale' => (bool) $pb['por_valor'],
                'qualification' => $pb['qualification'], 'is_active' => true,
                'created_at' => $c->fecha($pb['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($pb['updated_at']) ?? $c->momento(),
            ];

            // Nace sin fecha para que la historia venda de él; `Cierre` le pone el vencimiento real.
            if ($pb['expiration_date'] !== null) {
                $lotes[] = [
                    'business_product_id' => $pb['busines_products_id'], 'lot_code' => Lote::CODIGO,
                    'created_at' => $c->fecha($pb['created_at']) ?? $c->momento(),
                ];
            }
        }

        return $c->insertar('business_products', $ofertas) + $c->insertar('inventory_batches', $lotes);
    }

    private function origen(?string $origen): string
    {
        return Product::ORIGENES[$origen] ?? 'staff';
    }
}
