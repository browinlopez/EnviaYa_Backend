<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexCharge;
use App\Models\Conjunto\ComplexChargeRun;
use App\Models\Conjunto\ComplexFeeSetting;
use App\Models\Conjunto\ComplexPayment;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Models\Conjunto\ComplexStaff;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;

// Los de un mes se cobran cuando ese mes termina, sobre lo que seguía sin pagar.
final class InteresesDeMora
{
    public const CONCEPTO = 'Intereses de mora';

    public function __construct(private readonly CobrosDelConjunto $cobros) {}

    public function guardar(int $complexId, bool $prendidos, int $gracia): void
    {
        $a = ComplexFeeSetting::de($complexId);
        if ($prendidos && ComplexPaymentSetting::de($complexId)->due_day === null) {
            throw new DomainException('Pon primero qué día vence la cuota, en Recaudo.');
        }
        // Nunca hacia atrás: el vecino se entera antes de que empiecen a correr.
        $desde = $a->late_on ? $a->late_from : self::ahora()->startOfMonth()->addMonth();
        $a->fill(['late_on' => $prendidos, 'grace_days' => $gracia, 'late_from' => $prendidos ? $desde : null])->save();
    }

    public function ponerTasa(int $complexId, string $mes, float $tasa): void
    {
        $periodo = "{$mes}-01";
        if (ComplexChargeRun::where('complex_id', $complexId)->where('kind', ComplexChargeRun::INTERES)->where('period', $periodo)->where('status', ComplexChargeRun::HECHO)->exists()) {
            throw new DomainException('Los intereses de ese mes ya se cobraron. Anúlalos primero si la tasa estaba mal.');
        }
        DB::table('complex_late_rates')->upsert(['complex_id' => $complexId, 'period' => $periodo, 'rate' => $tasa, 'created_at' => now(), 'updated_at' => now()], ['complex_id', 'period'], ['rate', 'updated_at']);
    }

    // Lo llama el comando para el mes que acaba de cerrar.
    public function cobrarSiToca(int $complexId): ?ComplexChargeRun
    {
        $a = ComplexFeeSetting::de($complexId);
        $mes = self::ahora()->startOfMonth()->subMonth();
        if (! $a->late_on || $a->late_from?->format('Y-m') > $mes->format('Y-m')) {
            return null;
        }
        if (ComplexChargeRun::where('complex_id', $complexId)->where('kind', ComplexChargeRun::INTERES)->where('period', $mes->toDateString())->exists()) {
            return null;
        }
        if ($this->tasa($complexId, $mes) === null) {
            $this->pedirLaTasa($complexId, $mes);

            return null;
        }

        return $this->cobrar($complexId, $mes, null);
    }

    public function cobrar(int $complexId, CarbonImmutable $mes, ?int $quien): ComplexChargeRun
    {
        return DB::transaction(function () use ($complexId, $mes, $quien) {
            DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
            if (ComplexChargeRun::where('complex_id', $complexId)->where('kind', ComplexChargeRun::INTERES)->where('period', $mes->toDateString())->where('status', '<>', ComplexChargeRun::ANULADO)->exists()) {
                throw new DomainException('Los intereses de ese mes ya se cobraron.');
            }
            if (! $mes->endOfMonth()->isPast()) {
                throw new DomainException('Ese mes no ha terminado.');
            }
            $tasa = $this->tasa($complexId, $mes) ?? throw new DomainException('Falta la tasa de ese mes.');
            $corte = ComplexBalanceSheet::where('complex_id', $complexId)->where('is_current', true)->first();
            $fin = $mes->endOfMonth()->toDateString();
            // Un corte de esa fecha o posterior ya trae los intereses que la administración calculó.
            $yaVienen = $corte !== null && $corte->cutoff_date->toDateString() >= $fin;
            $filas = $corte === null || $yaVienen ? [] : $this->calcular($complexId, $corte, $mes, $tasa);
            $run = ComplexChargeRun::create([
                'complex_id' => $complexId, 'kind' => ComplexChargeRun::INTERES, 'period' => $mes, 'created_by' => $quien,
                'status' => $yaVienen || $corte === null ? ComplexChargeRun::OMITIDO : ComplexChargeRun::HECHO,
                'note' => $yaVienen ? 'La cartera vigente es posterior a ese mes.' : ($corte === null ? 'No hay cartera vigente.' : null),
                'units' => count($filas), 'total' => array_sum(array_column($filas, 'valor')),
            ]);
            $this->cobros->escribir($complexId, $filas, $mes, $mes->addMonth()->toDateString(), $run->id);

            return $run;
        });
    }

    /** @return list<array{unidad: int, tipo: string, concepto: string, valor: float}> */
    private function calcular(int $complexId, ComplexBalanceSheet $corte, CarbonImmutable $mes, float $tasa): array
    {
        $fin = $mes->endOfMonth()->toDateString();
        $a = ComplexFeeSetting::de($complexId);
        // El que ya reportó su pago no carga con lo que tarde la administración en confirmarlo.
        $pagos = DB::table('complex_payments')->where('complex_id', $complexId)->whereIn('status', [ComplexPayment::CONFIRMADO, ComplexPayment::POR_CONFIRMAR])
            ->where('paid_on', '>', $corte->cutoff_date->toDateString())->where('paid_on', '<=', $fin)->groupBy('complex_unit_id')->selectRaw('complex_unit_id, sum(amount) as pagado')
            ->pluck('pagado', 'complex_unit_id');
        $dias = $mes->daysInMonth;
        $tarde = $dias - min(ComplexPaymentSetting::de($complexId)->due_day ?? $dias, $dias);
        $parte = $tarde <= $a->grace_days ? 0.0 : $tarde / $dias;

        $filas = [];
        $renglones = CobrosDelConjunto::renglones($complexId, $corte, hasta: $fin)->where('period', '<=', $mes->toDateString())->get()->groupBy('complex_unit_id');
        foreach ($renglones as $unidad => $items) {
            $favor = -1 * (float) $items->where('amount', '<', 0)->sum('amount');
            $deudas = $items->where('amount', '>', 0);
            $capital = $deudas->whereNotIn('kind', ComplexCharge::ACCESORIOS);
            [$nuevas, $viejas] = $capital->partition(fn ($i) => (string) $i->period === $mes->toDateString());
            $valor = round(self::base(
                (float) ($pagos[$unidad] ?? 0) + $favor, (float) $deudas->whereIn('kind', ComplexCharge::ACCESORIOS)->sum('amount'),
                (float) $viejas->sum('amount'), (float) $nuevas->sum('amount'), $parte,
            ) * $tasa / 100);
            if ($valor > 0) {
                $filas[] = ['unidad' => (int) $unidad, 'tipo' => ComplexCharge::INTERES, 'concepto' => self::CONCEPTO, 'valor' => $valor];
            }
        }

        return $filas;
    }

    // Un pago cubre intereses y multas, luego lo más viejo. Nunca hay intereses sobre intereses.
    private static function base(float $pagado, float $accesorios, float $viejas, float $nuevas, float $parte): float
    {
        $queda = max(0.0, $pagado - $accesorios);
        $deViejas = max(0.0, $viejas - $queda);
        $deNuevas = max(0.0, $nuevas - max(0.0, $queda - $viejas));

        // Lo viejo debe el mes entero; lo del mes, solo desde que venció.
        return $deViejas + $deNuevas * $parte;
    }

    private function tasa(int $complexId, CarbonImmutable $mes): ?float
    {
        $t = DB::table('complex_late_rates')->where('complex_id', $complexId)->where('period', $mes->toDateString())->value('rate');

        return $t === null ? null : (float) $t;
    }

    private function pedirLaTasa(int $complexId, CarbonImmutable $mes): void
    {
        $primera = DB::table('complex_alert_sends')->insertOrIgnore(['complex_id' => $complexId, 'alert' => 'tasa', 'reference' => 'tasa-'.$mes->format('Y-m'), 'sent_at' => now()]) === 1;
        if ($primera) {
            AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($complexId), 'cuota_cobrada',
                'Falta la tasa de mora de '.$mes->locale('es')->isoFormat('MMMM').'. Sin ella no se cobran intereses.', ['complex_id' => $complexId]);
        }
    }

    private static function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone'));
    }
}
