<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCharge;
use App\Models\Conjunto\ComplexChargeRun;
use App\Models\Conjunto\ComplexFeeSetting;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Models\Conjunto\ComplexStaff;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// La cuota de cada mes se cobra sola, una vez, según la regla que puso el conjunto.
final class CuotasDelConjunto
{
    public function __construct(
        private readonly CarteraDelConjunto $cartera,
        private readonly CobrosDelConjunto $cobros,
        private readonly CoeficientesDelConjunto $coeficientes,
        private readonly UnidadDelConjunto $unidades,
    ) {}

    /** @return array<string, mixed> */
    public function resumen(int $complexId): array
    {
        $a = ComplexFeeSetting::de($complexId);
        $filas = DB::query()->fromSub($this->calculo($complexId, $a), 'x')
            ->selectRaw('count(*) filter (where cuota + fijos > 0) as pagan, coalesce(sum(cuota + fijos), 0) as total, count(*) filter (where cuota is null) as sin_calcular')->first();

        return [
            'ajustes' => $a->ficha(), 'coeficientes' => $this->coeficientes->resumen($complexId), 'due_day' => ComplexPaymentSetting::de($complexId)->due_day,
            'mes' => ['apartamentos' => (int) $filas->pagan, 'total' => (float) $filas->total, 'sin_calcular' => (int) $filas->sin_calcular],
            'proximo' => $this->proximo($complexId, $a)?->toDateString(),
            'cobros' => ComplexChargeRun::where('complex_id', $complexId)->orderByDesc('id')->limit(24)->get()->map(fn (ComplexChargeRun $r) => $r->ficha())->values()->all(),
            'tasas' => DB::table('complex_late_rates')->where('complex_id', $complexId)->orderByDesc('period')->limit(12)->get()
                ->map(fn ($t) => ['period' => substr((string) $t->period, 0, 7), 'rate' => (float) $t->rate])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function apartamentos(int $complexId, array $f): array
    {
        [$pagina, $porPagina] = [(int) ($f['pagina'] ?? 1), (int) ($f['por_pagina'] ?? 25)];
        $q = DB::query()->fromSub($this->calculo($complexId, ComplexFeeSetting::de($complexId)), 'x')
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('tower', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('apartment', UnidadDelConjunto::codigoDeApartamento((string) $x)));
        $total = (clone $q)->count();
        $filas = $q->orderByRaw('length(tower), tower, length(apartment), apartment')->forPage($pagina, $porPagina)->get();
        $fijos = DB::table('complex_unit_extras')->whereIn('complex_unit_id', $filas->pluck('unidad'))->whereNull('ended_at')->orderBy('id')->get()->groupBy('complex_unit_id');

        return [
            'data' => $filas->map(fn ($u) => [
                'unit_id' => (int) $u->unidad, 'tower' => $u->tower, 'apartment' => $u->apartment,
                'fee' => $u->cuota === null ? null : (float) $u->cuota, 'by_hand' => $u->a_mano !== null, 'total' => (float) $u->cuota + (float) $u->fijos,
                'extras' => $fijos->get($u->unidad, collect())->map(fn ($x) => ['id' => (int) $x->id, 'concept' => $x->concept, 'amount' => (float) $x->amount])->values()->all(),
            ])->values()->all(),
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    /** @param  array<string, mixed>  $datos */
    public function guardar(int $complexId, array $datos): ComplexFeeSetting
    {
        return DB::transaction(function () use ($complexId, $datos) {
            $this->candado($complexId);
            $a = ComplexFeeSetting::de($complexId);
            $yaEstaba = $a->is_on;
            if (isset($datos['first_period'])) {
                $datos['first_period'] .= '-01';
            }
            $a->fill($datos);
            if ($a->is_on) {
                $this->queSePuedaCalcular($complexId, $a);
                if ($a->first_period === null || (! $yaEstaba && $a->first_period->format('Y-m') < self::ahora()->format('Y-m'))) {
                    throw new DomainException('Escoge desde qué mes se cobra: este o uno que venga.');
                }
            }
            $a->save();

            return $a;
        });
    }

    // En cero no paga cuota; vacío vuelve a la regla del conjunto.
    public function ponerAMano(int $complexId, string $torre, string $apto, ?float $valor): void
    {
        $unidad = $this->unidad($complexId, $torre, $apto);
        DB::table('complex_unit_fees')->upsert(
            ['complex_unit_id' => $unidad, 'complex_id' => $complexId, 'amount' => $valor, 'created_at' => now(), 'updated_at' => now()], ['complex_unit_id'], ['amount', 'updated_at'],
        );
    }

    public function agregarFijo(int $complexId, string $torre, string $apto, string $concepto, float $valor): void
    {
        $unidad = $this->unidad($complexId, $torre, $apto);
        $puesto = DB::table('complex_unit_extras')->insertOrIgnore([
            'complex_id' => $complexId, 'complex_unit_id' => $unidad, 'concept' => $concepto, 'amount' => $valor,
        ]);
        if ($puesto === 0) {
            throw new DomainException('Ese apartamento ya tiene un cobro fijo con ese nombre. Quítalo primero.');
        }
    }

    public function quitarFijo(int $complexId, int $id): bool
    {
        return DB::table('complex_unit_extras')->where('complex_id', $complexId)->where('id', $id)->whereNull('ended_at')->update(['ended_at' => now(), 'updated_at' => now()]) === 1;
    }

    // Si el servidor estuvo caído ese día, cobra después, pero solo el mes en curso.
    public function cobrarSiToca(int $complexId): ?ComplexChargeRun
    {
        $a = ComplexFeeSetting::de($complexId);
        $hoy = self::ahora();
        $mes = $hoy->startOfMonth();
        if (! $a->is_on || $hoy->day < $a->charge_day || $a->first_period?->format('Y-m') > $mes->format('Y-m')) {
            return null;
        }

        return $this->cobrar($complexId, $mes, null);
    }

    // Sin `quien` es el sistema: un mes que ya se tocó, aunque lo hayan anulado, no lo repite.
    public function cobrar(int $complexId, CarbonImmutable $mes, ?int $quien): ?ComplexChargeRun
    {
        return DB::transaction(function () use ($complexId, $mes, $quien) {
            $this->candado($complexId);
            $a = ComplexFeeSetting::de($complexId);
            $de = fn () => ComplexChargeRun::where('complex_id', $complexId)->where('kind', ComplexChargeRun::CUOTA)->where('period', $mes->toDateString());
            if ($quien === null && $de()->exists()) {
                return null;
            }
            if ($de()->where('status', ComplexChargeRun::HECHO)->exists()) {
                throw new DomainException('Ese mes ya se cobró.');
            }
            $run = $de()->where('status', ComplexChargeRun::OMITIDO)->first() ?? new ComplexChargeRun(['complex_id' => $complexId, 'kind' => ComplexChargeRun::CUOTA, 'period' => $mes]);
            $nombre = $mes->locale('es')->isoFormat('MMMM');
            $problema = $quien === null ? $this->porQueNo($complexId, $a, $mes, $nombre) : null;
            if ($problema !== null) {
                $run->fill(['status' => ComplexChargeRun::OMITIDO, 'note' => $problema])->save();
                $this->avisarALaAdministracion($complexId, "{$problema} Míralo en Cuota automática.");

                return $run;
            }
            $this->queSePuedaCalcular($complexId, $a);
            if ($this->cartera->laRetiraron($complexId)) {
                throw new DomainException('La cartera está retirada. Vuelve a usar un corte del histórico o empieza uno nuevo.');
            }
            $desde = $mes->setDay($a->charge_day)->toDateString();
            $this->cartera->queHayaCorte($complexId, $quien, CarbonImmutable::parse($desde)->subDay()->toDateString());

            $filas = $this->filas($complexId, $a);
            if ($filas === []) {
                throw new DomainException('Ningún apartamento tiene una cuota mayor que cero.');
            }
            $total = array_sum(array_column($filas, 'valor'));
            $unidades = array_values(array_unique(array_column($filas, 'unidad')));
            $run->fill(['status' => ComplexChargeRun::HECHO, 'note' => null, 'units' => count($unidades), 'total' => $total, 'created_by' => $quien])->save();
            $this->cobros->escribir($complexId, $filas, $mes, $desde, $run->id);
            foreach ($this->cartera->quienesLaVenPorUnidad($complexId, $unidades) as $quienes) {
                // Sin cifras: se lee en la pantalla bloqueada.
                AvisarAlConjunto::dispatch($quienes, 'cartera_actualizada', "Ya está la cuota de {$nombre} en el estado de cuenta de tu apartamento.", ['complex_id' => $complexId])->afterCommit();
            }
            $this->avisarALaAdministracion($complexId, "Se cobró la cuota de {$nombre} a ".count($unidades).(count($unidades) === 1 ? ' apartamento.' : ' apartamentos.'));

            return $run;
        });
    }

    // La cuota sin los cobros fijos: con ella se mide el tope de una multa.
    public function cuotaDe(int $complexId, int $unidad): ?float
    {
        $c = DB::query()->fromSub($this->calculo($complexId, ComplexFeeSetting::de($complexId)), 'x')->where('unidad', $unidad)->value('cuota');

        return $c === null || (float) $c <= 0 ? null : (float) $c;
    }

    // Pagan los que tienen coeficiente, cuota propia, cobros fijos, cartera o alguien confirmado.
    private function calculo(int $complexId, ComplexFeeSetting $a): Builder
    {
        [$regla, $valor] = $a->mode === ComplexFeeSetting::IGUAL ? ['?::numeric', $a->equal_amount] : ['?::numeric * k.coefficient / 100', $a->month_total];

        return DB::table('complex_units as u')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->leftJoin('complex_unit_coefficients as k', 'k.complex_unit_id', '=', 'u.id')
            ->leftJoin('complex_unit_fees as f', 'f.complex_unit_id', '=', 'u.id')
            ->leftJoinSub(DB::table('complex_unit_extras')->whereNull('ended_at')->groupBy('complex_unit_id')->selectRaw('complex_unit_id, sum(amount) as fijos'), 'e', 'e.complex_unit_id', '=', 'u.id')
            ->where('u.complex_id', $complexId)
            ->where(fn ($w) => $w->whereNotNull('k.coefficient')->orWhereNotNull('f.amount')->orWhereNotNull('e.fijos')
                ->orWhereExists(fn ($x) => $x->from('complex_balances as b')->join('complex_balance_sheets as s', 's.id', '=', 'b.sheet_id')
                    ->whereColumn('b.complex_unit_id', 'u.id')->whereNull('b.ended_at')->where('s.is_current', true))
                ->orWhereExists(fn ($x) => $x->from('complex_unit_memberships as m')->whereColumn('m.complex_unit_id', 'u.id')
                    ->whereNull('m.ended_at')->where('m.confirmation_status', 'confirmed')))
            ->select(['u.id as unidad', 't.code as tower', 'u.unit_code as apartment', 'f.amount as a_mano'])
            ->selectRaw("coalesce(f.amount, round({$regla})) as cuota, coalesce(e.fijos, 0) as fijos", [$valor]);
    }

    /** @return list<array{unidad: int, tipo: string, concepto: string, valor: float}> */
    private function filas(int $complexId, ComplexFeeSetting $a): array
    {
        $cuotas = DB::query()->fromSub($this->calculo($complexId, $a), 'x')->where('cuota', '>', 0)->orderBy('unidad')->get(['unidad', 'cuota'])
            ->map(fn ($u) => ['unidad' => (int) $u->unidad, 'tipo' => ComplexCharge::CUOTA, 'concepto' => $a->concept, 'valor' => (float) $u->cuota]);
        $fijos = DB::table('complex_unit_extras')->where('complex_id', $complexId)->whereNull('ended_at')->orderBy('id')->get()
            ->map(fn ($x) => ['unidad' => (int) $x->complex_unit_id, 'tipo' => ComplexCharge::FIJO, 'concepto' => (string) $x->concept, 'valor' => (float) $x->amount]);

        return array_values([...$cuotas->all(), ...$fijos->all()]);
    }

    private function queSePuedaCalcular(int $complexId, ComplexFeeSetting $a): void
    {
        if ($a->mode === ComplexFeeSetting::IGUAL) {
            if ($a->equal_amount === null) {
                throw new DomainException('Escribe cuánto paga cada apartamento.');
            }

            return;
        }
        if ($a->month_total === null) {
            throw new DomainException('Escribe cuánto se reparte en el mes.');
        }
        $c = $this->coeficientes->resumen($complexId);
        if (! $c['completo']) {
            throw new DomainException('Los coeficientes suman '.str_replace('.', ',', (string) $c['suma']).' % y deben sumar 100 %.');
        }
    }

    // Ante la duda no se cobra: es peor cobrarle dos veces a todo el conjunto.
    private function porQueNo(int $complexId, ComplexFeeSetting $a, CarbonImmutable $mes, string $nombre): ?string
    {
        try {
            $this->queSePuedaCalcular($complexId, $a);
        } catch (DomainException $e) {
            return "No se cobró la cuota de {$nombre}. ".$e->getMessage();
        }

        return match (true) {
            $this->cartera->laRetiraron($complexId) => "No se cobró la cuota de {$nombre}: la cartera está retirada.",
            $this->cartera->yaTraeLaCuota($complexId, $mes->toDateString()) => "No se cobró la cuota de {$nombre}: la cartera que subiste ya la trae.",
            $this->filas($complexId, $a) === [] => "No se cobró la cuota de {$nombre}: ningún apartamento tiene cuota.",
            default => null,
        };
    }

    private function proximo(int $complexId, ComplexFeeSetting $a): ?CarbonImmutable
    {
        if (! $a->is_on || $a->first_period === null) {
            return null;
        }
        $mes = max(self::ahora()->startOfMonth(), CarbonImmutable::parse($a->first_period->format('Y-m-d'), (string) config('app.timezone')));
        $hecho = ComplexChargeRun::where('complex_id', $complexId)->where('kind', ComplexChargeRun::CUOTA)->where('period', $mes->toDateString())->exists();

        return ($hecho ? $mes->addMonth() : $mes)->setDay($a->charge_day);
    }

    private function unidad(int $complexId, string $torre, string $apto): int
    {
        $this->cartera->queQuepa($complexId, $torre, $apto);

        return (int) $this->unidades->buscarOCrear($complexId, $torre, $apto);
    }

    private function avisarALaAdministracion(int $complexId, string $mensaje): void
    {
        AvisarAlConjunto::dispatch(ComplexStaff::administradoresDe($complexId), 'cuota_cobrada', $mensaje, ['complex_id' => $complexId])->afterCommit();
    }

    private function candado(int $complexId): void
    {
        DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
    }

    private static function ahora(): CarbonImmutable
    {
        return CarbonImmutable::now((string) config('app.timezone'));
    }
}
