<?php

declare(strict_types=1);

use App\Models\Product\Category;
use App\Services\CatalogoDeProductos;
use App\Support\ProductTypeSchema;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

const TIENDA_DE_OFICIO = ProductTypeSchema::TYPE_GROCERY;

const DROGUERIA_DE_OFICIO = ProductTypeSchema::TYPE_PHARMACY;

function negocioDelOficio(?int $tipo): int
{
    return (int) Tiendas::crear(['type' => $tipo])->id;
}

/** @return list<string> */
function loQueLeOfreceElBuscador(int $negocio, string $texto = ''): array
{
    return array_column(app(CatalogoDeProductos::class)->buscar($texto, $negocio, 50), 'name');
}

it('a una droguería no se le ofrece detergente, y a una tienda no acetaminofén', function () {
    Surtido::producto(['name' => 'DETERGENTE LIQUIDO 1 LT', 'category_id' => Surtido::categoria('Aseo', TIENDA_DE_OFICIO)->id]);
    Surtido::producto(['name' => 'ACETAMINOFEN 500 MG', 'category_id' => Surtido::categoria('Dolor', DROGUERIA_DE_OFICIO)->id]);

    expect(loQueLeOfreceElBuscador(negocioDelOficio(DROGUERIA_DE_OFICIO)))->toBe(['ACETAMINOFEN 500 MG'])
        ->and(loQueLeOfreceElBuscador(negocioDelOficio(TIENDA_DE_OFICIO)))->toBe(['DETERGENTE LIQUIDO 1 LT']);
});

it('el filtro del oficio también manda cuando se escribe algo', function () {
    Surtido::producto(['name' => 'ACEITE DE COCINA 900ML', 'category_id' => Surtido::categoria('Abarrotes', TIENDA_DE_OFICIO)->id]);
    Surtido::producto(['name' => 'ACEITE CORPORAL BEBE', 'category_id' => Surtido::categoria('Dermo', DROGUERIA_DE_OFICIO)->id]);

    expect(loQueLeOfreceElBuscador(negocioDelOficio(DROGUERIA_DE_OFICIO), 'aceite'))->toBe(['ACEITE CORPORAL BEBE']);
});

it('un negocio sin tipo sigue viéndolo todo', function () {
    Surtido::producto(['name' => 'ARROZ', 'category_id' => Surtido::categoria('Abarrotes', TIENDA_DE_OFICIO)->id]);
    Surtido::producto(['name' => 'IBUPROFENO', 'category_id' => Surtido::categoria('Medicina', DROGUERIA_DE_OFICIO)->id]);

    expect(loQueLeOfreceElBuscador(negocioDelOficio(null)))->toHaveCount(2);
});

it('un producto sin categoría, o en una categoría fuera del pivote, se le ofrece a todos', function () {
    $huerfana = Category::create(['name' => 'Sin clasificar V3', 'state' => 1]);
    Surtido::producto(['name' => 'PRODUCTO SIN CLASIFICAR']);
    Surtido::producto(['name' => 'COSA RARA', 'category_id' => $huerfana->id]);

    foreach ([TIENDA_DE_OFICIO, DROGUERIA_DE_OFICIO] as $tipo) {
        expect(loQueLeOfreceElBuscador(negocioDelOficio($tipo)))->toBe(['COSA RARA', 'PRODUCTO SIN CLASIFICAR']);
    }
});

it('lo apagado sigue sin ofrecerse, filtro o no filtro', function () {
    $apagado = Surtido::producto(['name' => 'RETIRADO DEL MERCADO', 'category_id' => Surtido::categoria('Medicina', DROGUERIA_DE_OFICIO)->id]);
    $apagado->forceFill(['status' => 0])->save();

    expect(loQueLeOfreceElBuscador(negocioDelOficio(DROGUERIA_DE_OFICIO)))->toBeEmpty();
});

it('el escáner no filtra por oficio: lo que se tiene en la mano existe', function () {
    Surtido::producto([
        'name' => 'PAÑITOS HUMEDOS', 'barcode' => '7702999000011',
        'category_id' => Surtido::categoria('Aseo', TIENDA_DE_OFICIO)->id,
    ]);
    $drogueria = negocioDelOficio(DROGUERIA_DE_OFICIO);

    $ficha = app(CatalogoDeProductos::class)->porCodigo('7702999000011', $drogueria);

    expect(loQueLeOfreceElBuscador($drogueria))->toBeEmpty()
        ->and($ficha)->not->toBeNull()->and($ficha['name'])->toBe('PAÑITOS HUMEDOS');
});
