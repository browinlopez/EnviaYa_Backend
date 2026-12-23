<?php

declare(strict_types=1);

namespace App\Exports\Impulsadores;

use App\Exports\Compartido\SinFormulas;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

// Con esta hoja Contabilidad transfiere: los datos de pago son los del corte, no los de hoy.
class CortesDeImpulsadoresExport extends SinFormulas implements FromCollection, ShouldAutoSize, WithHeadings
{
    /** @param  Collection<int, \stdClass>  $cortes */
    public function __construct(private readonly Collection $cortes) {}

    public function headings(): array
    {
        return ['Corte', 'Impulsador', 'Código', 'Desde', 'Hasta', 'Descargas', 'Total', 'Estado',
            'Documento', 'Medio', 'Banco', 'Tipo de cuenta', 'Cuenta', 'Pagado el', 'Referencia'];
    }

    public function collection(): Collection
    {
        return $this->cortes->map(fn ($c) => [
            $c->id, $c->promoter_name, $c->promoter_code, $c->period_from, $c->period_to,
            (int) $c->downloads_count, (int) $c->total, $c->status,
            trim(($c->document_type ?? '').' '.($c->document_number ?? '')), $c->payout_method, $c->payout_bank,
            $c->payout_account_type, $c->payout_account, $c->paid_at, $c->payment_reference,
        ]);
    }
}
