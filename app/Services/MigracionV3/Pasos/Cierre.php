<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;

/** Devuelve lo que `Preparacion` abrió para la historia y deja cada secuencia en el mayor id. */
final class Cierre implements Paso
{
    public function nombre(): string
    {
        return 'cierre';
    }

    public function ejecutar(Contexto $c): int
    {
        $n = $c->actualizar('promotions', array_map(fn ($p) => [
            'id' => $p['promotion_id'], 'start_date' => $c->fecha($p['start_date']), 'end_date' => $c->fecha($p['end_date']),
            'max_uses' => $p['max_usos'], 'status' => $p['state'],
        ], $c->filas('promotions')));

        $n += $c->actualizar('coupons', array_map(fn ($k) => [
            'id' => $k['id'], 'starts_at' => $k['starts_at'], 'ends_at' => $k['ends_at'], 'max_uses' => $k['max_uses'],
            'max_uses_per_user' => $k['max_uses_per_user'], 'status' => $k['state'],
        ], $c->filas('coupons')));

        // El lote nació sin fecha para que la historia vendiera de él; ahora vence cuando dice MySQL.
        $n += $c->actualizar('inventory_batches', array_values(array_map(fn ($pb) => [
            'business_product_id' => $pb['busines_products_id'], 'expiration_date' => $pb['expiration_date'],
        ], array_filter($c->filas('products_business'), fn ($pb) => $pb['expiration_date'] !== null))), 'business_product_id');

        $vinculos = [];
        foreach ($c->filas('business_domiciliary') as $v) {
            $vinculos[$v['busines_id'].'|'.$v['domiciliary_id']] = (int) $v['state'];
        }
        foreach ($c->db()->table('business_couriers')->get() as $v) {
            $real = $vinculos[$v->business_id.'|'.$v->courier_id] ?? null;
            if ($real === null) {
                $c->hallazgo('business_domiciliary', $v->courier_id, 'vinculo_sin_origen', "domiciliario con pedidos del negocio {$v->business_id} sin vínculo: queda en 0");
            }
            if ((int) $v->status !== ($real ?? 0)) {
                $n += $c->db()->table('business_couriers')->where('business_id', $v->business_id)->where('courier_id', $v->courier_id)
                    ->update(['status' => $real ?? 0]);
            }
        }

        return $n + $this->secuencias($c);
    }

    private function secuencias(Contexto $c): int
    {
        $tablas = $c->db()->select(
            'SELECT n.nspname AS esquema, c.relname AS tabla FROM pg_attribute a JOIN pg_class c ON c.oid = a.attrelid'
            ." JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname IN ('app', 'audit') AND c.relkind = 'r'"
            ." AND a.attname = 'id' AND (a.attidentity <> '' OR pg_get_serial_sequence(n.nspname || '.' || c.relname, 'id') IS NOT NULL)",
        );
        foreach ($tablas as $t) {
            $c->alinear($t->esquema, $t->tabla);
        }

        return count($tablas);
    }
}
