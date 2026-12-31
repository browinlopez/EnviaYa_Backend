<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexBudget;
use App\Models\Conjunto\ComplexLedgerCategory;
use App\Models\Conjunto\ComplexLedgerEntry;
use App\Services\FotosDeCasos;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// Ingresos, gastos y presupuesto. No es contabilidad oficial: es lo que recibe el contador.
final class ContabilidadDelConjunto
{
    public const CUOTAS = 'Cuotas de administración';

    // Más movimientos en un mes no caben en un informe que se pueda leer.
    private const TOPE_DEL_INFORME = 3000;

    public function __construct(private readonly FotosDeCasos $archivos) {}

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function lista(int $complexId, array $f): array
    {
        $mes = self::mes($f['mes'] ?? null);
        $porPagina = (int) ($f['por_pagina'] ?? 25);
        $pagina = (int) ($f['pagina'] ?? 1);
        $q = $this->movimientos($complexId, $mes)
            ->when($f['tipo'] ?? null, fn ($w, $x) => $w->where('e.kind', $x))
            ->when($f['categoria'] ?? null, fn ($w, $x) => $w->where('e.category_id', $x));
        $total = (clone $q)->count();

        return [
            'data' => $q->forPage($pagina, $porPagina)->get()->map(fn ($e) => self::fila($e))->values()->all(),
            'resumen' => $this->resumen($complexId, $mes),
            'categorias' => $this->categorias($complexId),
            'los_vecinos_lo_ven' => $this->losVecinosLoVen($complexId),
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    /** @return array<string, mixed>|null */
    public function uno(int $complexId, int $id): ?array
    {
        $e = $this->base($complexId)->where('e.id', $id)->first();

        return $e === null ? null : self::fila($e) + ['soportes' => $this->archivos->conTipo(FotosDeCasos::DE_UN_GASTO, $id), 'cerrado' => $this->cierreDe($complexId, CarbonImmutable::parse($e->happened_on)) !== null];
    }

    /** @return array<string, mixed> */
    public function resumen(int $complexId, CarbonImmutable $mes): array
    {
        $porCategoria = DB::table('complex_ledger_entries as e')->join('complex_ledger_categories as c', 'c.id', '=', 'e.category_id')
            ->where('e.complex_id', $complexId)->whereNull('e.voided_at')->whereBetween('e.happened_on', self::dias($mes))
            ->groupBy('e.kind', 'c.name')->orderByRaw('sum(e.amount) desc')->selectRaw('e.kind, c.name, sum(e.amount) as total')->get();
        $de = fn (string $tipo) => $porCategoria->where('kind', $tipo)->map(fn ($c) => ['name' => (string) $c->name, 'total' => (float) $c->total])->values()->all();
        $cuotas = $this->cuotas($complexId, $mes);
        $ingresos = $de(ComplexLedgerCategory::INGRESO);
        if ($cuotas !== 0.0) {
            array_unshift($ingresos, ['name' => self::CUOTAS, 'total' => $cuotas]);
        }
        $gastos = $de(ComplexLedgerCategory::GASTO);
        $entro = array_sum(array_column($ingresos, 'total'));
        $salio = array_sum(array_column($gastos, 'total'));
        $cierre = $this->cierreDe($complexId, $mes);

        return [
            'mes' => $mes->format('Y-m'), 'ingresos' => $ingresos, 'gastos' => $gastos,
            'entro' => $entro, 'salio' => $salio, 'queda' => $entro - $salio,
            'cierre' => $cierre === null ? null : ['at' => Carbon::parse($cierre->closed_at)->toIso8601String(), 'by' => $cierre->name],
            // El mes en curso sigue recibiendo pagos: cerrarlo dejaría afuera los que falten.
            'se_puede_cerrar' => $cierre === null && $mes->lessThan(self::mes(null)),
        ];
    }

    /** @return array{year: int, categorias: list<array{id: int, name: string, presupuesto: float, gastado: float}>} */
    public function presupuesto(int $complexId, int $anio): array
    {
        $this->sembrar($complexId);
        $gastado = DB::table('complex_ledger_entries')->where('complex_id', $complexId)->where('kind', ComplexLedgerCategory::GASTO)->whereNull('voided_at')
            ->whereBetween('happened_on', ["{$anio}-01-01", "{$anio}-12-31"])->groupBy('category_id')->selectRaw('category_id, sum(amount) as total')->pluck('total', 'category_id');
        $pensado = DB::table('complex_budgets')->where('complex_id', $complexId)->where('year', $anio)->pluck('amount', 'category_id');

        return ['year' => $anio, 'categorias' => array_values(DB::table('complex_ledger_categories')->where('complex_id', $complexId)->where('kind', ComplexLedgerCategory::GASTO)
            ->orderBy('id')->get(['id', 'name', 'is_active'])
            // Una inactiva sigue saliendo si ese año tuvo gastos o presupuesto: si no, no cuadraría.
            ->filter(fn ($c) => $c->is_active || isset($gastado[$c->id]) || isset($pensado[$c->id]))
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => (string) $c->name, 'presupuesto' => (float) ($pensado[$c->id] ?? 0), 'gastado' => (float) ($gastado[$c->id] ?? 0)])->all())];
    }

    /** @param  list<array{category_id: int, amount: float|int|string}>  $renglones */
    public function guardarPresupuesto(int $complexId, int $anio, array $renglones): void
    {
        DB::transaction(function () use ($complexId, $anio, $renglones) {
            $this->candado($complexId);
            foreach ($renglones as $r) {
                $this->categoriaDe($complexId, (int) $r['category_id'], ComplexLedgerCategory::GASTO);
                ComplexBudget::updateOrCreate(['complex_id' => $complexId, 'year' => $anio, 'category_id' => $r['category_id']], ['amount' => $r['amount']]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $datos
     * @param  list<UploadedFile>  $soportes
     */
    public function anotar(int $complexId, int $quien, array $datos, array $soportes): ComplexLedgerEntry
    {
        return DB::transaction(function () use ($complexId, $quien, $datos, $soportes) {
            $this->candado($complexId);
            $this->abierto($complexId, (string) $datos['happened_on']);
            $this->categoriaDe($complexId, (int) $datos['category_id'], (string) $datos['kind'], activa: true);
            $e = ComplexLedgerEntry::create(['complex_id' => $complexId, 'created_by' => $quien] + $datos);
            $this->archivos->guardar(FotosDeCasos::DE_UN_GASTO, $e->id, $soportes, $quien);

            return $e;
        });
    }

    /** @param  array<string, mixed>  $datos */
    public function corregir(int $complexId, int $id, array $datos): ?ComplexLedgerEntry
    {
        return $this->cambiar($complexId, $id, function (ComplexLedgerEntry $e) use ($complexId, $datos) {
            $this->abierto($complexId, (string) $datos['happened_on']);
            $this->categoriaDe($complexId, (int) $datos['category_id'], $e->kind, activa: (int) $datos['category_id'] !== $e->category_id);
            $e->update(collect($datos)->except('kind')->all());
        });
    }

    public function anular(int $complexId, int $id, int $quien, string $motivo): ?ComplexLedgerEntry
    {
        return $this->cambiar($complexId, $id, fn (ComplexLedgerEntry $e) => $e->update(['voided_at' => now(), 'voided_by' => $quien, 'void_reason' => $motivo]));
    }

    /** @param  array{kind: string, name: string}  $datos */
    public function crearCategoria(int $complexId, array $datos): ComplexLedgerCategory
    {
        return DB::transaction(function () use ($complexId, $datos) {
            $this->candado($complexId);
            $this->sembrar($complexId);
            $this->sinRepetir($complexId, $datos['kind'], $datos['name']);

            return ComplexLedgerCategory::create(['complex_id' => $complexId, 'is_active' => true] + $datos);
        });
    }

    /** @param  array{name: string, is_active: bool}  $datos */
    public function cambiarCategoria(int $complexId, int $id, array $datos): ?ComplexLedgerCategory
    {
        return DB::transaction(function () use ($complexId, $id, $datos) {
            $this->candado($complexId);
            $c = ComplexLedgerCategory::where('complex_id', $complexId)->whereKey($id)->first();
            if ($c !== null) {
                $this->sinRepetir($complexId, $c->kind, $datos['name'], $id);
                $c->update($datos);
            }

            return $c;
        });
    }

    public function cerrar(int $complexId, int $quien, string $mes): void
    {
        DB::transaction(function () use ($complexId, $quien, $mes) {
            $this->candado($complexId);
            $dia = self::mes($mes);
            if ($dia->greaterThanOrEqualTo(self::mes(null))) {
                throw new DomainException('Ese mes todavía no termina. Ciérralo cuando acabe.');
            }
            if ($this->cierreDe($complexId, $dia) !== null) {
                throw new DomainException('Ese mes ya está cerrado.');
            }
            DB::table('complex_ledger_closings')->insert(['complex_id' => $complexId, 'month' => $dia->toDateString(), 'closed_by' => $quien, 'closed_at' => now()]);
        });
    }

    public function reabrir(int $complexId, int $quien, string $mes): void
    {
        DB::transaction(function () use ($complexId, $quien, $mes) {
            $this->candado($complexId);
            $cambio = DB::table('complex_ledger_closings')->where('complex_id', $complexId)->where('month', self::mes($mes)->toDateString())->whereNull('reopened_at')
                ->update(['reopened_by' => $quien, 'reopened_at' => now()]);
            if ($cambio === 0) {
                throw new DomainException('Ese mes no está cerrado.');
            }
        });
    }

    public function dejarVer(int $complexId, bool $si): void
    {
        DB::table('complex_ledger_settings')->upsert(['complex_id' => $complexId, 'neighbours_see' => $si, 'created_at' => now(), 'updated_at' => now()], ['complex_id'], ['neighbours_see', 'updated_at']);
    }

    // Solo meses cerrados y por categoría: sin proveedores ni soportes, y sin cifras que aún cambian.
    /** @return array{la_comparten: bool, meses: list<array<string, mixed>>} */
    public function delVecino(int $complexId): array
    {
        if (! $this->losVecinosLoVen($complexId)) {
            return ['la_comparten' => false, 'meses' => []];
        }
        $meses = DB::table('complex_ledger_closings')->where('complex_id', $complexId)->whereNull('reopened_at')->orderByDesc('month')->limit(12)->pluck('month');

        return ['la_comparten' => true, 'meses' => array_values($meses->map(fn ($m) => collect($this->resumen($complexId, CarbonImmutable::parse($m)))
            ->only(['mes', 'ingresos', 'gastos', 'entro', 'salio', 'queda'])->all())->all())];
    }

    /** @return array<string, mixed> */
    public function paraElInforme(int $complexId, string $mes): array
    {
        $dia = self::mes($mes);
        $movimientos = $this->movimientos($complexId, $dia)->whereNull('e.voided_at')->reorder('e.happened_on')->orderBy('e.id')->limit(self::TOPE_DEL_INFORME + 1)->get();
        if ($movimientos->count() > self::TOPE_DEL_INFORME) {
            throw new DomainException('Ese mes tiene demasiados movimientos para un solo informe. Escríbenos y te ayudamos.');
        }
        $c = DB::table('residential_complexes')->where('id', $complexId)->first(['name', 'tax_id']);

        return [
            'conjunto' => (string) $c->name, 'nit' => $c->tax_id, 'mes' => $dia, 'resumen' => $this->resumen($complexId, $dia),
            'movimientos' => $movimientos->map(fn ($e) => self::fila($e))->values()->all(),
            'presupuesto' => array_values(array_filter($this->presupuesto($complexId, $dia->year)['categorias'], fn ($p) => $p['presupuesto'] > 0 || $p['gastado'] > 0)),
        ];
    }

    public static function mes(?string $mes): CarbonImmutable
    {
        return CarbonImmutable::parse(($mes ?? now((string) config('app.timezone'))->format('Y-m')).'-01', (string) config('app.timezone'));
    }

    // Un pago suma el mes en que se confirma y resta el que se anula: no toca un mes cerrado.
    private function cuotas(int $complexId, CarbonImmutable $mes): float
    {
        $en = fn (string $columna) => (float) DB::table('complex_payments')->where('complex_id', $complexId)->whereNotNull('receipt_number')
            ->where($columna, '>=', $mes)->where($columna, '<', $mes->addMonth())->sum('amount');

        return $en('decided_at') - $en('voided_at');
    }

    /** @param  callable(ComplexLedgerEntry): mixed  $hacer */
    private function cambiar(int $complexId, int $id, callable $hacer): ?ComplexLedgerEntry
    {
        return DB::transaction(function () use ($complexId, $id, $hacer) {
            $this->candado($complexId);
            $e = ComplexLedgerEntry::where('complex_id', $complexId)->whereKey($id)->first();
            if ($e === null) {
                return null;
            }
            if ($e->voided_at !== null) {
                throw new DomainException('Ese movimiento ya está anulado.');
            }
            $this->abierto($complexId, $e->happened_on->toDateString());
            $hacer($e);

            return $e;
        });
    }

    private function abierto(int $complexId, string $fecha): void
    {
        $mes = CarbonImmutable::parse($fecha);
        if ($this->cierreDe($complexId, $mes) !== null) {
            throw new DomainException(ucfirst($mes->locale('es')->isoFormat('MMMM [de] YYYY')).' está cerrado. Reábrelo para cambiarlo.');
        }
    }

    private function cierreDe(int $complexId, CarbonImmutable $mes): ?object
    {
        return DB::table('complex_ledger_closings as z')->leftJoin('users as q', 'q.id', '=', 'z.closed_by')->where('z.complex_id', $complexId)
            ->where('z.month', $mes->startOfMonth()->toDateString())->whereNull('z.reopened_at')->first(['z.closed_at', 'q.name']);
    }

    private function categoriaDe(int $complexId, int $id, string $tipo, bool $activa = false): void
    {
        $esta = DB::table('complex_ledger_categories')->where('id', $id)->where('complex_id', $complexId)->where('kind', $tipo)->when($activa, fn ($q) => $q->where('is_active', true))->exists();
        if (! $esta) {
            throw new DomainException('Escoge una categoría de tu conjunto.');
        }
    }

    private function sinRepetir(int $complexId, string $tipo, string $nombre, ?int $menos = null): void
    {
        $hay = DB::table('complex_ledger_categories')->where('complex_id', $complexId)->where('kind', $tipo)->whereRaw('lower(name) = lower(?)', [$nombre])
            ->when($menos !== null, fn ($q) => $q->where('id', '<>', $menos))->exists();
        if ($hay) {
            throw new DomainException('Ya hay una categoría con ese nombre.');
        }
    }

    /** @return list<array{id: int, kind: string, name: string, is_active: bool}> */
    private function categorias(int $complexId): array
    {
        $this->sembrar($complexId);

        return array_values(DB::table('complex_ledger_categories')->where('complex_id', $complexId)->orderBy('kind')->orderBy('id')->get(['id', 'kind', 'name', 'is_active'])
            ->map(fn ($c) => ['id' => (int) $c->id, 'kind' => (string) $c->kind, 'name' => (string) $c->name, 'is_active' => (bool) $c->is_active])->all());
    }

    private function sembrar(int $complexId): void
    {
        if (DB::table('complex_ledger_categories')->where('complex_id', $complexId)->exists()) {
            return;
        }
        $filas = [];
        foreach (ComplexLedgerCategory::DE_FABRICA as $tipo => $nombres) {
            foreach ($nombres as $n) {
                $filas[] = ['complex_id' => $complexId, 'kind' => $tipo, 'name' => $n, 'created_at' => now(), 'updated_at' => now()];
            }
        }
        // Dos pestañas a la vez no las repiten: decide el índice único.
        DB::table('complex_ledger_categories')->insertOrIgnore($filas);
    }

    private function losVecinosLoVen(int $complexId): bool
    {
        return (bool) DB::table('complex_ledger_settings')->where('complex_id', $complexId)->value('neighbours_see');
    }

    private function candado(int $complexId): void
    {
        DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
    }

    private function base(int $complexId): Builder
    {
        return DB::table('complex_ledger_entries as e')->join('complex_ledger_categories as c', 'c.id', '=', 'e.category_id')
            ->leftJoin('users as q', 'q.id', '=', 'e.created_by')->where('e.complex_id', $complexId)
            ->select(['e.*', 'c.name as categoria', 'q.name as quien']);
    }

    private function movimientos(int $complexId, CarbonImmutable $mes): Builder
    {
        return $this->base($complexId)->whereBetween('e.happened_on', self::dias($mes))->orderByDesc('e.happened_on')->orderByDesc('e.id');
    }

    /** @return array{string, string} */
    private static function dias(CarbonImmutable $mes): array
    {
        return [$mes->startOfMonth()->toDateString(), $mes->endOfMonth()->toDateString()];
    }

    /** @return array<string, mixed> */
    private static function fila(object $e): array
    {
        $dia = Carbon::parse($e->happened_on);

        return [
            'id' => (int) $e->id, 'kind' => $e->kind, 'category_id' => (int) $e->category_id, 'category' => $e->categoria,
            'happened_on' => $dia->toDateString(), 'description' => $e->description, 'supplier' => $e->supplier, 'amount' => (float) $e->amount,
            'by' => $e->quien, 'voided' => $e->voided_at !== null, 'void_reason' => $e->void_reason,
            'files_until' => $dia->max(Carbon::parse($e->created_at)->startOfDay())->addYear()->toDateString(),
        ];
    }
}
