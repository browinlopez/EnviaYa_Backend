<?php

declare(strict_types=1);

use App\Exports\Comercials\ReportGeneralComercial;
use App\Exports\Compartido\SinFormulas;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\FromView;
use Maatwebsite\Excel\Excel as FormatoExcel;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\V3\Logistica\Flota;
use Tests\V3\Ventas\Pedidos;

// Un texto que empieza por = se vuelve fórmula al abrir el libro: inyección en Excel.
test('el nombre de un negocio con =HYPERLINK llega al libro comercial como texto', function () {
    $e = Pedidos::armar();
    Flota::entregar($e, Flota::despachado($e), $e->domi);

    $malo = '=HYPERLINK("http://malo.test","Tienda")';
    DB::table('businesses')->where('id', $e->negocio->id)->update(['name' => $malo]);

    $binario = Excel::raw(
        new ReportGeneralComercial(now()->subDay(), now()->addDay()),
        FormatoExcel::XLSX,
    );

    $ruta = tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($ruta, $binario);
    $libro = IOFactory::load($ruta);
    @unlink($ruta);

    $hoja = $libro->getSheetByName('Top Negocios');

    // La base de pruebas trae otras tiendas: se busca la fila de esta en vez de suponer la 2.
    $fila = collect(range(2, $hoja->getHighestRow()))->first(fn ($f) => $hoja->getCell("A{$f}")->getValue() === $malo);

    expect($fila)->not->toBeNull()
        ->and($hoja->getCell("A{$fila}")->getDataType())->toBe(DataType::TYPE_STRING)
        ->and($hoja->getCell("B{$fila}")->getDataType())->toBe(DataType::TYPE_NUMERIC);

    foreach ($libro->getAllSheets() as $h) {
        foreach ($h->getCellCollection()->getCoordinates() as $coordenada) {
            expect($h->getCell($coordenada)->getDataType())
                ->not->toBe(DataType::TYPE_FORMULA, "{$h->getTitle()}!{$coordenada}");
        }
    }
});

test('toda hoja de app/Exports hereda el binder sin formulas', function () {
    $sueltas = [];

    $archivos = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Exports')));

    foreach ($archivos as $archivo) {
        if ($archivo->getExtension() !== 'php') {
            continue;
        }

        $relativa = str_replace([app_path().DIRECTORY_SEPARATOR, '.php', DIRECTORY_SEPARATOR], ['', '', '\\'], $archivo->getPathname());
        $clase = 'App\\'.$relativa;

        if (! class_exists($clase) || (new ReflectionClass($clase))->isAbstract()) {
            continue;
        }

        $esHoja = is_subclass_of($clase, FromArray::class)
            || is_subclass_of($clase, FromCollection::class)
            || is_subclass_of($clase, FromQuery::class)
            || is_subclass_of($clase, FromView::class);

        if ($esHoja && ! is_subclass_of($clase, SinFormulas::class)) {
            $sueltas[] = $clase;
        }
    }

    expect($sueltas)->toBe([]);
});
