<?php

declare(strict_types=1);

namespace App\Services\MigracionV3\Pasos;

use App\Services\MigracionV3\Contexto;

// Los atributos por tipo de negocio. Estaban en «deben estar vacias» y el 4-dic dejaron de estarlo.
final class Modulos implements Paso
{
    /* El legado: `<tipo>_product_id` y `products_id`; la V3: `id` y `product_id`. */
    /** @var array<string, array{clave: string, columnas: list<string>, fechas: bool}> */
    private const MODULOS = [
        'pharmacy_products' => [
            'clave' => 'pharmacy_product_id',
            'columnas' => ['active_ingredient', 'dosage', 'presentation'],
            'fechas' => false,
        ],
        'grocery_products' => [
            'clave' => 'grocery_product_id',
            'columnas' => ['brand', 'size'],
            'fechas' => false,
        ],
        'restaurant_products' => [
            'clave' => 'restaurant_product_id',
            'columnas' => ['food_type', 'portion_size', 'is_vegan', 'is_gluten_free', 'allergens'],
            'fechas' => true,
        ],
        'car_parts_products' => [
            'clave' => 'car_part_product_id',
            'columnas' => ['brand', 'model', 'year', 'oem_code', 'compatibility'],
            'fechas' => true,
        ],
    ];

    public function nombre(): string
    {
        return 'modulos';
    }

    public function ejecutar(Contexto $c): int
    {
        $productos = $c->porClave('products', 'products_id');
        $n = 0;

        foreach (self::MODULOS as $tabla => $modulo) {
            $filas = [];
            $vistos = [];

            foreach ($c->filas($tabla) as $fila) {
                $origen = (int) $fila[$modulo['clave']];
                $producto = (int) $fila['products_id'];

                // El producto se pudo quedar fuera en `Catalogo`: sin el, la clave ajena no deja entrar.
                if (! isset($productos[$producto])) {
                    $c->hallazgo($tabla, $origen, 'sin_producto', "el producto $producto no esta en la V3: no se pasa");

                    continue;
                }

                // En la V3 `product_id` es UNICO y en el legado no lo era: gana la primera.
                if (isset($vistos[$producto])) {
                    $c->hallazgo($tabla, $origen, 'producto_repetido', "ya entro la ficha $vistos[$producto]: no se pasa");

                    continue;
                }
                $vistos[$producto] = $origen;

                $nueva = ['id' => $origen, 'product_id' => $producto];
                foreach ($modulo['columnas'] as $columna) {
                    $nueva[$columna] = $fila[$columna] ?? null;
                }

                // El vencimiento se mudo a la tienda (`products_business`), menos donde la V3 lo conserva.
                if (array_key_exists('expiration_date', $fila)) {
                    $nueva['expiration_date'] = $c->fecha($fila['expiration_date']);
                }

                if ($modulo['fechas']) {
                    $nueva['created_at'] = $c->fecha($fila['created_at'] ?? null) ?? $c->momento();
                    $nueva['updated_at'] = $c->fecha($fila['updated_at'] ?? null) ?? $c->momento();
                }

                $filas[] = $nueva;
            }

            $n += $filas === [] ? 0 : $c->insertar($tabla, $filas);
        }

        return $n;
    }
}
