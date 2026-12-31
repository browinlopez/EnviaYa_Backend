<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexCharge;
use App\Models\Conjunto\ComplexChargeRun;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Lo que cobra el sistema va aparte del corte: así un Excel nuevo no lo borra ni lo repite.
final class CobrosDelConjunto
{
    // En el Excel solo hay un nombre: por él se sabe qué no genera intereses.
    public const ES_ACCESORIO = "concept ~* 'inter[eé]s|multa|sanci[oó]n'";

    // Todo lo que debe cada apartamento: lo del corte más lo que se cobró después.
    public static function renglones(int $complexId, ?ComplexBalanceSheet $corte, bool $conCobros = true, ?string $hasta = null): Builder
    {
        $tipo = 'case when '.self::ES_ACCESORIO." then 'interes' else 'cuota' end";
        $q = DB::table('complex_balances')->where('sheet_id', $corte->id ?? 0)->whereNull('ended_at')
            ->selectRaw("id, null::bigint as charge_id, complex_unit_id, {$tipo} as kind, concept, period, amount");
        if ($conCobros) {
            $q->unionAll(DB::table('complex_charges')->where('complex_id', $complexId)->whereNull('voided_at')
                ->when($corte, fn ($w) => $w->where('charged_on', '>', $corte->cutoff_date->toDateString()))
                ->when($hasta, fn ($w) => $w->where('charged_on', '<=', $hasta))
                ->selectRaw('null::bigint as id, id as charge_id, complex_unit_id, kind, concept, period, amount'));
        }

        return DB::query()->fromSub($q, 'b');
    }

    /** @param  list<array{unidad: int, tipo: string, concepto: string, valor: float}>  $filas */
    public function escribir(int $complexId, array $filas, CarbonImmutable $periodo, string $desde, ?int $run): void
    {
        $dia = $this->diaQueCuenta($complexId, $desde);
        foreach (array_chunk($filas, 500) as $trozo) {
            DB::table('complex_charges')->insert(array_map(fn ($f) => [
                'complex_id' => $complexId, 'complex_unit_id' => $f['unidad'], 'run_id' => $run, 'kind' => $f['tipo'], 'concept' => $f['concepto'],
                'period' => $periodo->toDateString(), 'amount' => $f['valor'], 'charged_on' => $dia,
            ], $trozo));
        }
    }

    public function multa(int $complexId, int $unidad, string $concepto, float $valor): ComplexCharge
    {
        $hoy = CarbonImmutable::now((string) config('app.timezone'));

        return ComplexCharge::create([
            'complex_id' => $complexId, 'complex_unit_id' => $unidad, 'kind' => ComplexCharge::MULTA, 'concept' => $concepto,
            'period' => $hoy->startOfMonth()->toDateString(), 'amount' => $valor, 'charged_on' => $this->diaQueCuenta($complexId, $hoy->toDateString()),
        ]);
    }

    public function anular(int $complexId, int $id, string $motivo): bool
    {
        $c = ComplexCharge::where('complex_id', $complexId)->whereKey($id)->whereNull('voided_at')->first();
        if ($c?->kind === ComplexCharge::MULTA && DB::table('complex_fines')->where('charge_id', $id)->exists()) {
            throw new DomainException('Es una multa: anúlala desde el llamado, en Convivencia.');
        }

        return (bool) $c?->update(['voided_at' => now(), 'void_reason' => $motivo]);
    }

    public function anularElMes(int $complexId, int $id, string $motivo): ?ComplexChargeRun
    {
        return DB::transaction(function () use ($complexId, $id, $motivo) {
            DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
            $run = ComplexChargeRun::where('complex_id', $complexId)->whereKey($id)->first();
            if ($run === null) {
                return null;
            }
            if ($run->status !== ComplexChargeRun::HECHO) {
                throw new DomainException('Ese cobro ya no está vigente. Actualiza la página.');
            }
            DB::table('complex_charges')->where('run_id', $run->id)->whereNull('voided_at')->update(['voided_at' => now(), 'void_reason' => $motivo, 'updated_at' => now()]);
            $run->update(['status' => ComplexChargeRun::ANULADO, 'note' => $motivo]);

            return $run;
        });
    }

    // Con fecha del corte o anterior no contaría: quedaría cobrado y nadie lo vería.
    private function diaQueCuenta(int $complexId, string $dia): string
    {
        $corte = ComplexBalanceSheet::where('complex_id', $complexId)->where('is_current', true)->first()?->cutoff_date->toDateString();

        return $corte !== null && $corte >= $dia ? CarbonImmutable::parse($corte)->addDay()->toDateString() : $dia;
    }
}
