<?php

declare(strict_types=1);

namespace App\Exports\Compartido;

use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

// Membrete de los Excel de VeciPa'Ya: franja con logo y documento, título, alcance y fecha.
trait MembreteDeMarca
{
    protected function vestirMembrete(Worksheet $hoja, string $ultima, string $marca = '1B1464'): void
    {
        $hoja->mergeCells("A1:{$ultima}1");
        $hoja->getStyle("A1:{$ultima}1")->applyFromArray([
            'font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $marca]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_RIGHT, 'indent' => 1],
        ]);
        $hoja->getRowDimension(1)->setRowHeight(42);
        $this->logoDeMarca($hoja);
        $hoja->getStyle('A2')->getFont()->setBold(true)->setSize(16)->getColor()->setRGB($marca);
        $hoja->getRowDimension(2)->setRowHeight(26);
        $hoja->getStyle('A3')->getFont()->setSize(11)->getColor()->setRGB('4A4867');
        $hoja->getStyle('A4')->getFont()->setItalic(true)->setSize(9)->getColor()->setRGB('8A88A3');
    }

    /** Encabezado y pie de cada página impresa; el «&» de los códigos se duplica. */
    protected function encabezadoDeImpresion(Worksheet $hoja, string $izquierda, string $derecha, string $pie): void
    {
        $texto = fn (string $t) => str_replace('&', '&&', $t);
        $hoja->getHeaderFooter()
            ->setOddHeader('&L&B'.$texto($izquierda).'&B&R&9'.$texto($derecha))
            ->setOddFooter('&L&8'.$texto($pie).'&R&8Página &P de &N');
    }

    private function logoDeMarca(Worksheet $hoja): void
    {
        $archivo = resource_path('marca/logotipo-blanco.png');
        if (! is_file($archivo)) {
            return;
        }

        $logo = new Drawing;
        $logo->setName("VeciPa'Ya");
        $logo->setDescription("Logo de VeciPa'Ya");
        $logo->setPath($archivo);
        $logo->setHeight(52);
        $logo->setCoordinates('A1');
        $logo->setOffsetX(6);
        $logo->setOffsetY(2);
        $logo->setWorksheet($hoja);
    }
}
