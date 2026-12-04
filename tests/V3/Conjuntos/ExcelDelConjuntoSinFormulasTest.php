<?php

declare(strict_types=1);

use App\Exports\Conjunto\ReporteDelConjuntoExport;
use Maatwebsite\Excel\Excel as FormatoExcel;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;

it('el Excel del reporte no ejecuta fórmulas escritas por vecinos o domiciliarios', function () {
    $malos = ['=HYPERLINK("http://malo.test","Torre 1")', '=1+1', '+SUM(A1:A2)', '@cmd'];
    $datos = [
        'periodo' => ['desde' => '2026-11-01', 'hasta' => '2026-11-26', 'dias' => 26],
        'libro' => [
            'entradas' => 2, 'entradas_anterior' => 0, 'pedidos_recibidos' => 3, 'visitantes' => 1,
            'identificacion' => ['codigo' => 1, 'cedula' => 0, 'manual' => 1],
            'por_dia' => [['dia' => '2026-11-25', 'etiqueta' => '25 nov', 'entradas' => 2]],
            'por_torre' => collect([['torre' => $malos[0], 'pedidos' => 3]]),
            'domiciliarios' => collect([['nombre' => $malos[1], 'entradas' => 1, 'por_qr' => 1.0, 'minutos' => 4]]),
            'celadores' => collect([['nombre' => $malos[2], 'activo' => true, 'entradas' => 1, 'por_qr' => null, 'salidas' => 0]]),
        ],
    ];

    $ruta = (string) tempnam(sys_get_temp_dir(), 'xlsx');
    file_put_contents($ruta, Excel::raw(new ReporteDelConjuntoExport($datos, $malos[3]), FormatoExcel::XLSX));
    $libro = IOFactory::load($ruta);
    @unlink($ruta);

    $textos = [];
    foreach ($libro->getAllSheets() as $hoja) {
        foreach ($hoja->getCellCollection()->getCoordinates() as $celda) {
            $c = $hoja->getCell($celda);
            expect($c->getDataType())->not->toBe(DataType::TYPE_FORMULA, $hoja->getTitle().'!'.$celda);
            $textos[] = (string) $c->getValue();
        }
    }

    expect($textos)->toContain($malos[0])->toContain($malos[1]);
});
