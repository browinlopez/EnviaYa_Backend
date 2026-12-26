<?php

declare(strict_types=1);

use App\Exports\Conjunto\ReporteDelConjuntoExport;
use App\Exports\Impulsadores\CortesDeImpulsadoresExport;
use Maatwebsite\Excel\Excel as FormatoExcel;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

// Los Excel salen con el membrete del informe de inversionistas: franja con logo y pie.
function libroDe(object $export, string $muestra): Spreadsheet
{
    $ruta = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($ruta, Excel::raw($export, FormatoExcel::XLSX));
    if ($dir = getenv('MUESTRAS_XLSX')) {
        copy($ruta, rtrim($dir, '/\\').'/'.$muestra);
    }
    $libro = IOFactory::createReader('Xlsx')->setIncludeCharts(true)->load($ruta);
    @unlink($ruta);

    return $libro;
}

it('el reporte del conjunto lleva el membrete y conserva sus gráficas', function () {
    $datos = [
        'periodo' => ['desde' => '2026-11-01', 'hasta' => '2026-11-26', 'dias' => 26],
        'libro' => [
            'entradas' => 2, 'entradas_anterior' => 1, 'pedidos_recibidos' => 3, 'visitantes' => 1,
            'identificacion' => ['codigo' => 1, 'cedula' => 0, 'manual' => 1],
            'por_dia' => [['dia' => '2026-11-25', 'etiqueta' => '25 nov', 'entradas' => 2]],
            'por_torre' => collect([['torre' => 'Torre 1', 'pedidos' => 3]]),
            'domiciliarios' => collect([['nombre' => 'Carlos R.', 'entradas' => 1, 'por_qr' => 1.0, 'minutos' => 4]]),
            'celadores' => collect([['nombre' => 'Celador Prueba', 'activo' => true, 'entradas' => 1, 'por_qr' => null, 'salidas' => 0]]),
        ],
    ];

    $libro = libroDe(new ReporteDelConjuntoExport($datos, 'Conjunto Andarríos'), 'muestra-conjunto.xlsx');

    foreach ($libro->getAllSheets() as $hoja) {
        expect($hoja->getCell('A1')->getValue())->toBe('Reporte del conjunto')
            ->and($hoja->getRowDimension(1)->getRowHeight())->toEqual(42)
            ->and($hoja->getStyle('A1')->getFill()->getStartColor()->getRGB())->toBe('1B1464')
            ->and($hoja->getHeaderFooter()->getOddHeader())->toContain("VeciPa'Ya · Reporte del conjunto")
            ->and($hoja->getHeaderFooter()->getOddFooter())->toContain('Sin nombres de residentes');
        if (is_file(resource_path('marca/logotipo-blanco.png'))) {
            expect($hoja->getDrawingCollection()->count())->toBeGreaterThanOrEqual(1);
        }
    }

    expect($libro->getSheet(0)->getChartCollection()->count())->toBeGreaterThan(0);
});

it('los cortes de impulsadores llevan el membrete y la plata con formato de pesos', function () {
    $cortes = collect([(object) [
        'id' => 7, 'promoter_name' => 'Ana Paga', 'promoter_code' => 'IMP700', 'period_from' => '2026-12-01', 'period_to' => '2026-12-24',
        'downloads_count' => 4, 'total' => '10000', 'status' => 'pendiente', 'document_type' => 'CC', 'document_number' => '1012345678',
        'payout_method' => 'nequi', 'payout_bank' => null, 'payout_account_type' => null, 'payout_account' => '3015550099',
        'paid_at' => null, 'payment_reference' => null,
    ]]);

    $hoja = libroDe(new CortesDeImpulsadoresExport($cortes, null, 'pendiente'), 'muestra-impulsadores.xlsx')->getSheet(0);

    expect($hoja->getCell('A1')->getValue())->toBe('Pagos a impulsadores')
        ->and($hoja->getCell('A2')->getValue())->toBe('Cortes de impulsadores')
        ->and($hoja->getCell('A3')->getValue())->toContain('Estado: pendiente')
        ->and($hoja->getCell('A6')->getValue())->toBe('Corte')
        ->and($hoja->getCell('G7')->getValue())->toBe(10000)
        ->and($hoja->getStyle('G7')->getNumberFormat()->getFormatCode())->toBe('"$"#,##0');
});
