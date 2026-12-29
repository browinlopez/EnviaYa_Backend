<?php

declare(strict_types=1);

namespace App\Exports\Conjunto;

use App\Exports\Compartido\MembreteDeMarca;
use App\Exports\Compartido\SinFormulas;
use Carbon\CarbonImmutable;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;

// Sin cédulas ni teléfonos: el archivo sale del panel y ya no se puede borrar a los 30 días.
class InvitacionesExport extends SinFormulas implements FromArray, WithEvents, WithStrictNullComparison, WithTitle
{
    use MembreteDeMarca;

    private const CABECERA = ['Torre', 'Apartamento', 'Quién invitó', 'Motivo', 'Hizo la invitación', 'Día de la visita', 'Estado', 'Se registraron', 'Entraron'];

    /**
     * @param  array{invitaciones: int, registradas: int, entraron: int, apartamentos: int}  $cifras
     * @param  list<array<string, mixed>>  $filas
     */
    public function __construct(private readonly string $conjunto, private readonly array $cifras, private readonly array $filas) {}

    public function title(): string
    {
        return 'Visitas';
    }

    /** @return list<list<mixed>> */
    public function array(): array
    {
        $c = $this->cifras;

        return array_merge([
            ['Visitas del conjunto'], ['Invitaciones de visita'], [$this->conjunto],
            ["{$c['invitaciones']} invitaciones de {$c['apartamentos']} apartamentos · {$c['registradas']} personas registradas · {$c['entraron']} entraron"],
            [], self::CABECERA,
        ], array_map(fn ($f) => [
            $f['tower'], $f['apartment'], $f['resident'], $f['title'] ?? '',
            CarbonImmutable::parse($f['created_at'])->format('d/m/Y g:i a'), CarbonImmutable::parse($f['visit_date'])->format('d/m/Y'),
            ucfirst((string) $f['status']), $f['registered'], $f['entered'],
        ], $this->filas));
    }

    /** @return array<class-string, callable> */
    public function registerEvents(): array
    {
        return [AfterSheet::class => function (AfterSheet $e): void {
            $hoja = $e->sheet->getDelegate();
            $this->vestirMembrete($hoja, 'I');
            $hoja->getStyle('A6:I6')->applyFromArray([
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1B1464']],
            ]);
            foreach (['A' => 14, 'B' => 14, 'C' => 30, 'D' => 24, 'E' => 22, 'F' => 18, 'G' => 12, 'H' => 16, 'I' => 12] as $col => $ancho) {
                $hoja->getColumnDimension($col)->setWidth($ancho);
            }
            $hoja->setAutoFilter('A6:I'.max(6, count($this->filas) + 6));
            $hoja->freezePane('A7');
        }];
    }
}
