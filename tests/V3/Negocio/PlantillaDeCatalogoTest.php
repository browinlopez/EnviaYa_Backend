<?php

declare(strict_types=1);

use App\Imports\LectorDeArchivoDeCatalogo;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\V3\Catalogo\Surtido;
use Tests\V3\Negocios\Tiendas;

function libroDeLaPlantillaDescargada(TestResponse $r): Spreadsheet
{
    $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
    file_put_contents($ruta, $r->streamedContent());

    return IOFactory::load($ruta);
}

it('la plantilla es un excel con productos, instrucciones y la lista de categorías, sin filas de ejemplo', function () {
    [$dueno] = Tiendas::conDueno();
    $categoria = Surtido::categoria('Abarrotes');
    Sanctum::actingAs($dueno);

    $r = $this->get('/v1/negocio/productos/cargas/plantilla')->assertOk();
    $libro = libroDeLaPlantillaDescargada($r);

    expect($r->headers->get('content-type'))->toContain('spreadsheetml')
        ->and(array_map(fn ($h) => $h->getTitle(), $libro->getAllSheets()))->toBe(['Productos', 'Instrucciones', 'Listas'])
        ->and($libro->getSheet(0)->rangeToArray('A1:C1')[0])->toBe(['Código de barras', 'Precio', 'Cantidad'])
        ->and($libro->getSheetByName('Listas')->getCell('A2')->getValue())->toBe($categoria->name)
        ->and($libro->getSheet(0)->getCell('A2')->getValue())->toBeNull();
});

it('con mi catálogo trae los productos de mi tienda y no los del vecino', function () {
    [$dueno, $negocio] = Tiendas::conDueno();
    $vecino = Tiendas::crear();
    Surtido::oferta($negocio, 3400, 12, producto: Surtido::producto(['name' => 'Arroz Diana 500 g', 'barcode' => '7702511000014']));
    Surtido::oferta($vecino, 2000, 5, producto: Surtido::producto(['name' => 'Cerveza del vecino', 'barcode' => '7700000000001']));
    Sanctum::actingAs($dueno);

    $hoja = libroDeLaPlantillaDescargada(
        $this->get('/v1/negocio/productos/cargas/plantilla?con=productos')->assertOk(),
    )->getSheet(0);

    // El código como texto: así no se vuelve 7,70251E+12.
    expect($hoja->getCell('A2')->getValue())->toBe('7702511000014')
        ->and($hoja->getCell('B2')->getValue())->toEqual(3400)
        ->and($hoja->getCell('C2')->getValue())->toEqual(12)
        ->and($hoja->getCell('A3')->getValue())->toBeNull();
});

it('de un archivo con varias hojas se lee la primera', function () {
    $libro = new Spreadsheet;
    $libro->getActiveSheet()->fromArray([['codigo_barras', 'precio', 'cantidad'], ['7702511000014', 3400, 12]]);
    $libro->createSheet()->fromArray([['esto', 'es', 'ayuda'], ['no', 'se', 'importa']]);
    $ruta = tempnam(sys_get_temp_dir(), 'varias').'.xlsx';
    (new Xlsx($libro))->save($ruta);

    $filas = app(LectorDeArchivoDeCatalogo::class)->leer($ruta);

    expect($filas)->toHaveCount(1)->and((string) $filas[0]['codigo_barras'])->toBe('7702511000014');
});
