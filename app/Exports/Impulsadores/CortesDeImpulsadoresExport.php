<?php

declare(strict_types=1);

namespace App\Exports\Impulsadores;

use App\Exports\Inversionista\Hojas\HojaDelInforme;
use Carbon\Carbon;
use Illuminate\Support\Collection;

// Con esta hoja Contabilidad transfiere: los datos de pago son los del corte, no los de hoy.
class CortesDeImpulsadoresExport extends HojaDelInforme
{
    /**
     * @param  Collection<int, \stdClass>  $cortes
     * @param  array{0: Carbon, 1: Carbon}|null  $rango
     */
    public function __construct(private readonly Collection $cortes, private readonly ?array $rango = null, private readonly ?string $estado = null)
    {
        parent::__construct(['generado' => now('America/Bogota')->toIso8601String()]);
    }

    public function title(): string
    {
        return 'Cortes';
    }

    protected function documento(): string
    {
        return 'Pagos a impulsadores';
    }

    protected function encabezado(): string
    {
        return 'Cortes de impulsadores';
    }

    protected function pie(): string
    {
        return "Uso interno del equipo de VeciPa'Ya · datos de pago del corte";
    }

    protected function alcance(): string
    {
        $fecha = fn (Carbon $f) => $f->locale('es')->isoFormat('D MMM YYYY');
        $partes = [$this->rango ? 'Del '.$fecha($this->rango[0]).' al '.$fecha($this->rango[1]) : 'Todos los cortes'];
        $partes[] = $this->estado ? 'Estado: '.$this->estado : 'Todos los estados';
        $partes[] = $this->cortes->count().' '.($this->cortes->count() === 1 ? 'corte' : 'cortes');

        return implode(' · ', $partes);
    }

    protected function columnas(): array
    {
        return ['A' => 9, 'B' => 26, 'C' => 13, 'D' => 12, 'E' => 12, 'F' => 11, 'G' => 13, 'H' => 12,
            'I' => 18, 'J' => 13, 'K' => 16, 'L' => 14, 'M' => 18, 'N' => 18, 'O' => 18];
    }

    protected function cuerpo(): void
    {
        $this->tabla(
            ['Corte', 'Impulsador', 'Código', 'Desde', 'Hasta', 'Descargas', 'Total', 'Estado',
                'Documento', 'Medio', 'Banco', 'Tipo de cuenta', 'Cuenta', 'Pagado el', 'Referencia'],
            $this->cortes->map(fn ($c) => [
                (int) $c->id, $c->promoter_name, $c->promoter_code, $c->period_from, $c->period_to,
                (int) $c->downloads_count, (int) $c->total, $c->status,
                trim(($c->document_type ?? '').' '.($c->document_number ?? '')), $c->payout_method, $c->payout_bank,
                $c->payout_account_type, $c->payout_account, $c->paid_at, $c->payment_reference,
            ])->all(),
            [5 => self::ENTERO, 6 => self::PESOS],
        );
    }
}
