<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;
use RuntimeException;

/** Catálogos: los de la semilla se comprueban id por id; áreas y categorías se pasan. */
final class Catalogos implements Paso
{
    // Origen => [tabla V3, columna id del origen]: la app y las direcciones citan estos ids.
    private const SEMBRADOS = [
        'countries' => ['countries', 'id'],
        'departments' => ['departments', 'id'],
        'municipalities' => ['municipalities', 'id'],
        'document_types' => ['document_types', 'id'],
        'alias' => ['address_aliases', 'alias_id'],
        'payment_methods' => ['payment_methods', 'methods_id'],
        'payment_forms' => ['payment_forms', 'forms_id'],
        'category_business' => ['business_categories', 'id'],
    ];

    public function nombre(): string
    {
        return 'catalogos';
    }

    public function ejecutar(Contexto $c): int
    {
        foreach (self::SEMBRADOS as $origen => [$tabla, $id]) {
            $faltan = array_diff(
                array_map(fn ($f) => (int) $f[$id], $c->filas($origen)),
                $c->db()->table($tabla)->pluck('id')->map(fn ($v) => (int) $v)->all(),
            );
            if ($faltan !== []) {
                throw new RuntimeException("La semilla de {$tabla} no trae ".count($faltan).' ids que usa MySQL.');
            }
        }

        return $this->areas($c) + $this->categorias($c);
    }

    private function areas(Contexto $c): int
    {
        $sembradas = $c->db()->table('areas')->pluck('code', 'id')->all();
        $filas = [];
        foreach ($c->filas('areas') as $a) {
            if (isset($sembradas[$a['id']]) && $sembradas[$a['id']] !== $a['code']) {
                throw new RuntimeException("El área {$a['id']} es «{$a['code']}» en MySQL y otra en la semilla.");
            }
            $filas[] = [
                'id' => $a['id'], 'code' => $a['code'], 'name' => $a['name'], 'description' => $a['description'],
                'is_system' => (bool) $a['is_system'], 'status' => (int) $a['state'],
                'created_at' => $c->fecha($a['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($a['updated_at']) ?? $c->momento(),
            ];
        }
        $c->db()->table('areas')->upsert($filas, ['id'], ['code', 'name', 'description', 'is_system', 'status']);

        // Lo que ve cada área en producción manda; un módulo nuevo de la V3 que MySQL no tiene se queda.
        $modulos = array_map(fn ($m) => [
            'area_id' => $m['area_id'], 'module' => $m['module'],
            'can_view' => (bool) $m['can_view'], 'can_manage' => (bool) $m['can_manage'],
            'created_at' => $c->fecha($m['created_at']) ?? $c->momento(), 'updated_at' => $c->fecha($m['updated_at']) ?? $c->momento(),
        ], $c->filas('area_module'));
        $c->db()->table('area_modules')->upsert($modulos, ['area_id', 'module'], ['can_view', 'can_manage']);

        $soloV3 = $c->db()->table('area_modules')->count() - count($modulos);
        if ($soloV3 > 0) {
            $c->hallazgo('area_modules', null, 'solo_en_la_v3', "{$soloV3} permisos de la semilla V3 que MySQL no tiene; se conservan");
        }

        return count($filas) + count($modulos);
    }

    private function categorias(Contexto $c): int
    {
        $n = $c->insertar('categories', array_map(fn ($k) => [
            'id' => $k['category_id'], 'name' => $k['name'], 'description' => $k['description'],
            'status' => (int) $k['state'], 'business_category_id' => $k['business_category_id'],
        ], $c->filas('category')));

        return $n + $c->insertar('category_business_categories', array_map(fn ($k) => [
            'id' => $k['id'], 'category_id' => $k['category_id'], 'business_category_id' => $k['business_category_id'],
        ], $c->filas('category_category_business')));
    }
}
