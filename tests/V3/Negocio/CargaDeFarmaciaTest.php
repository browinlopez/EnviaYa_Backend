<?php

declare(strict_types=1);

use App\Models\Business;
use App\Models\Product\CatalogUpload;
use App\Models\Product\Category;
use App\Models\Product\PharmacyProduct;
use App\Models\Product\Product;
use App\Models\User;
use App\Services\PlantillaDeCatalogo;
use App\Support\ProductTypeSchema;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

beforeEach(fn () => Storage::fake('local'));

const COLUMNAS_DE_DROGUERIA_V3 = [
    'codigo_barras', 'nombre', 'marca', 'categoria', 'precio', 'cantidad',
    'presentacion', 'contenido', 'registro_invima', 'requiere_formula', 'principio_activo', 'dosis',
];

/** @return array{0: User, 1: Business, 2: Category} */
function negocioDeOficioConCategoria(int $tipo): array
{
    [$dueno, $negocio] = Tiendas::conDueno(['type' => $tipo]);

    return [$dueno, $negocio, Surtido::categoria('Dolor y fiebre', $tipo)];
}

function csvDeDrogueriaV3(array $filas, array $encabezados = COLUMNAS_DE_DROGUERIA_V3): UploadedFile
{
    $lineas = [implode(',', $encabezados)];
    foreach ($filas as $f) {
        $lineas[] = implode(',', array_map(fn ($v) => '"'.str_replace('"', '""', (string) $v).'"', $f));
    }

    return UploadedFile::fake()->createWithContent('catalogo.csv', implode("\n", $lineas));
}

function subirCargaDeDrogueria(User $dueno, UploadedFile $archivo): CatalogUpload
{
    Sanctum::actingAs($dueno);
    $id = test()->post('/v1/negocio/productos/cargas', ['archivo' => $archivo], ['Accept' => 'application/json'])
        ->assertStatus(202)->json('data.catalog_upload_id');

    return CatalogUpload::findOrFail($id);
}

/** @return list<mixed> */
function cabeceraDeLaPlantillaV3(int $negocio): array
{
    $hoja = (new PlantillaDeCatalogo)->generar($negocio)->getSheetByName('Productos');
    // La última columna se pregunta antes de leer celdas: getCell crea la que no existe.
    $ultima = $hoja->getHighestColumn();

    return $hoja->rangeToArray("A1:{$ultima}1")[0];
}

it('la plantilla de una droguería trae las seis de siempre, los comunes y las de droguería', function () {
    [, $negocio] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    expect(cabeceraDeLaPlantillaV3((int) $negocio->id))->toBe([
        'Código de barras', 'Precio', 'Cantidad', 'Nombre', 'Marca', 'Categoría',
        'Contenido', 'Presentación', 'Necesita frío',
        'Registro INVIMA', 'Requiere fórmula', 'Principio activo', 'Dosis',
    ]);
});

it('CONTROL: la plantilla de una tienda trae los comunes y ninguna de droguería', function () {
    [, $negocio] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_GROCERY);

    expect(cabeceraDeLaPlantillaV3((int) $negocio->id))->toBe([
        'Código de barras', 'Precio', 'Cantidad', 'Nombre', 'Marca', 'Categoría',
        'Contenido', 'Presentación', 'Necesita frío',
    ]);
});

it('lo que una droguería escribe en sus columnas se guarda en el producto y en su ficha de farmacia', function () {
    [$dueno, , $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    $carga = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([
        ['7702057000011', 'ACETAMINOFÉN MK 500 MG', 'MK', $cat->name, '3800', '40',
            'Caja', '10 tabletas', 'INVIMA 2010M-014567', 'No', 'Acetaminofén', '500 mg'],
    ]));

    $producto = Product::where('barcode', '7702057000011')->firstOrFail();
    $farmacia = PharmacyProduct::where('product_id', $producto->id)->firstOrFail();

    expect($carga->estado)->toBe('terminada')->and($carga->creados)->toBe(1)
        ->and($carga->resumen['errores'])->toBeEmpty()
        ->and($producto->content)->toBe('10 tabletas')->and($producto->presentation)->toBe('Caja')
        ->and($farmacia->registro_invima)->toBe('INVIMA 2010M-014567')
        ->and($farmacia->requiere_formula)->toBeFalse()
        ->and($farmacia->active_ingredient)->toBe('Acetaminofén')->and($farmacia->dosage)->toBe('500 mg');
});

it('lo que pide fórmula queda marcado, se escriba Sí, si, 1 o X', function () {
    [$dueno, , $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    $carga = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3(array_map(
        fn ($i, $si) => ["770205700002{$i}", "MEDICAMENTO {$i}", 'MK', $cat->name, '9500', '20',
            'Caja', '12 cápsulas', '', $si, 'Activo', '500 mg'],
        [1, 2, 3, 4],
        ['Sí', 'si', '1', 'X'],
    )));

    expect($carga->resumen['errores'])->toBeEmpty()->and($carga->creados)->toBe(4)
        ->and(PharmacyProduct::where('requires_prescription', true)->count())->toBe(4);
});

it('sin datos de droguería no se inventa una ficha de farmacia vacía', function () {
    [$dueno, , $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([
        ['7702057000031', 'ALCOHOL ANTISÉPTICO 700 ML', 'JGB', $cat->name, '6500', '30', 'Frasco', '700 ml', '', '', '', ''],
    ]));

    $producto = Product::where('barcode', '7702057000031')->firstOrFail();

    expect($producto->presentation)->toBe('Frasco')->and($producto->content)->toBe('700 ml')
        ->and(PharmacyProduct::where('product_id', $producto->id)->exists())->toBeFalse();
});

it('una celda rara en la fórmula se queja, pero el producto sí queda en la tienda', function () {
    [$dueno, $negocio, $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    $carga = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([
        ['7702057000041', 'IBUPROFENO MK 400 MG', 'MK', $cat->name, '5200', '25',
            'Caja', '10 tabletas', 'INVIMA 2011M-001122', 'consultar', 'Ibuprofeno', '400 mg'],
    ]));

    $producto = Product::where('barcode', '7702057000041')->firstOrFail();
    $farmacia = PharmacyProduct::where('product_id', $producto->id)->firstOrFail();

    // «consultar» no es sí ni no: adivinar «no» dejaría libre un medicamento que quizá pide fórmula.
    expect($carga->creados)->toBe(1)->and($carga->resumen['errores'])->toHaveCount(1)
        ->and($carga->resumen['errores'][0]['motivo'])->toContain('escribe Sí o No')
        ->and($carga->resumen['errores'][0]['fila'])->toBe(2)
        ->and(DB::table('business_products')->where('business_id', $negocio->id)
            ->where('product_id', $producto->id)->where('is_active', true)->exists())->toBeTrue()
        ->and($farmacia->registro_invima)->toBe('INVIMA 2011M-001122')
        ->and($farmacia->requiere_formula)->toBeFalse();
});

it('subir dos veces el archivo actualiza el precio y no duplica la ficha de farmacia', function () {
    [$dueno, $negocio, $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);
    $fila = ['7702057000051', 'OMEPRAZOL 20 MG', 'Genfar', $cat->name, '7800', '22',
        'Caja', '14 cápsulas', 'INVIMA 2013M-004455', 'No', 'Omeprazol', '20 mg'];

    subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([$fila]));
    $fila[4] = '8300';
    $segunda = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([$fila]));

    $producto = Product::where('barcode', '7702057000051')->firstOrFail();

    expect($segunda->actualizados)->toBe(1)->and($segunda->creados)->toBe(0)
        ->and(PharmacyProduct::where('product_id', $producto->id)->count())->toBe(1)
        ->and((float) DB::table('business_products')->where('business_id', $negocio->id)
            ->where('product_id', $producto->id)->value('price'))->toBe(8300.0);
});

it('una droguería sube su archivo con solo las seis columnas de siempre', function () {
    [$dueno, , $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_PHARMACY);

    $carga = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3(
        [['7702057000061', 'SUERO ORAL PEDIALYTE', 'Pedialyte', $cat->name, '9900', '14']],
        array_slice(COLUMNAS_DE_DROGUERIA_V3, 0, 6),
    ));

    expect($carga->estado)->toBe('terminada')->and($carga->creados)->toBe(1)
        ->and($carga->resumen['errores'])->toBeEmpty()
        ->and(PharmacyProduct::count())->toBe(0);
});

it('CONTROL: una tienda que manda las columnas de droguería no escribe ficha de farmacia', function () {
    [$dueno, , $cat] = negocioDeOficioConCategoria(ProductTypeSchema::TYPE_GROCERY);

    $carga = subirCargaDeDrogueria($dueno, csvDeDrogueriaV3([
        ['7702011000011', 'ARROZ DIANA 500 G', 'Diana', $cat->name, '4800', '10',
            'Bolsa', '500 g', 'INVIMA 2010M-000000', 'Sí', 'arroz', '500 g'],
    ]));

    expect($carga->creados)->toBe(1)->and($carga->resumen['errores'])->toBeEmpty()
        ->and(PharmacyProduct::count())->toBe(0);
});
