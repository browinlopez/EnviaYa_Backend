<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Imports\FilasDeCartera;
use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexUnitMembership;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

// El estado de cuenta que sube la administración. Solo consulta: aquí no se cobra ni se paga.
final class CarteraDelConjunto
{
    public const TOPE_FILAS = 5000;

    // Con más errores que estos el archivo está mal armado: no hace falta listarlos todos.
    private const TOPE_ERRORES = 100;

    private const TOPE_VALOR = 1_000_000_000;

    public function __construct(private readonly FilasDeCartera $lector, private readonly UnidadDelConjunto $unidades) {}

    /**
     * @return array{filas: list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>, errores: list<array{fila: int, motivo: string}>, resumen: array<string, mixed>}
     */
    public function revisar(int $complexId, string $ruta): array
    {
        $crudas = $this->lector->leer($ruta);
        $faltan = $crudas === [] ? [] : array_diff(FilasDeCartera::COLUMNAS, array_keys((array) reset($crudas)));
        if ($crudas === [] || $faltan !== [] || count($crudas) > self::TOPE_FILAS) {
            return $this->revisado([], [['fila' => 1, 'motivo' => match (true) {
                $crudas === [] => 'El archivo no tiene filas.',
                $faltan !== [] => 'Falta la columna '.implode(', ', $faltan).'. Usa la plantilla.',
                default => 'El archivo pasa de '.number_format(self::TOPE_FILAS, 0, ',', '.').' filas.',
            }]], 0);
        }

        $catalogo = $this->catalogo($complexId);
        $filas = $errores = $vistas = [];
        $nuevos = 0;
        foreach ($crudas as $n => $cruda) {
            $torre = UnidadDelConjunto::codigoDeTorre(self::texto($cruda['torre'] ?? null));
            $apto = UnidadDelConjunto::codigoDeApartamento(self::texto($cruda['apartamento'] ?? null));
            $concepto = Str::squish(self::texto($cruda['concepto'] ?? null));
            $periodo = FilasDeCartera::periodo($cruda['periodo'] ?? null);
            $saldo = FilasDeCartera::dinero($cruda['saldo'] ?? null);

            $motivo = match (true) {
                $torre === null || $apto === null => 'Falta la torre o el apartamento.',
                $concepto === '' || mb_strlen($concepto) > 80 => 'Falta el concepto o pasa de 80 letras.',
                $periodo === null => 'El periodo no se entiende. Escríbelo como 2026-12.',
                str_starts_with(self::texto($cruda['saldo'] ?? null), '=') => 'El saldo es una fórmula. Pega solo el valor.',
                $saldo === null => 'El saldo no es un número.',
                $saldo < 0 || $saldo > self::TOPE_VALOR => 'El saldo no puede ser negativo ni pasar de mil millones.',
                default => null,
            };
            if ($motivo === null) {
                $llave = implode('|', [$torre, $apto, Str::lower(Str::ascii($concepto)), $periodo]);
                $motivo = isset($vistas[$llave]) ? "Es igual a la fila {$vistas[$llave]}: mismo apartamento, concepto y periodo." : $this->noCabe($catalogo, (string) $torre, (string) $apto, $nuevos);
                $vistas[$llave] ??= $n;
            }
            if ($motivo !== null) {
                $errores[] = ['fila' => $n, 'motivo' => $motivo];

                continue;
            }
            $filas[] = ['torre' => (string) $torre, 'apartamento' => (string) $apto, 'concepto' => $concepto, 'periodo' => (string) $periodo, 'saldo' => (float) $saldo];
        }

        return $this->revisado($filas, $errores, $nuevos);
    }

    /**
     * Reemplaza la cartera anterior. O entra completa o no cambia nada.
     *
     * @param  list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>  $filas
     */
    public function guardar(int $complexId, int $quien, string $corte, array $filas): void
    {
        DB::transaction(function () use ($complexId, $quien, $corte, $filas) {
            // Dos cargas a la vez: la segunda espera y reemplaza a la primera completa.
            DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
            $unidad = [];
            foreach ($filas as $f) {
                $unidad["{$f['torre']}|{$f['apartamento']}"] ??= (int) $this->unidades->buscarOCrear($complexId, $f['torre'], $f['apartamento']);
            }
            DB::table('complex_balances')->where('complex_id', $complexId)->delete();
            foreach (array_chunk($filas, 500) as $trozo) {
                DB::table('complex_balances')->insert(array_map(fn ($f) => [
                    'complex_id' => $complexId, 'complex_unit_id' => $unidad["{$f['torre']}|{$f['apartamento']}"],
                    'concept' => $f['concepto'], 'period' => $f['periodo'], 'amount' => $f['saldo'], 'created_at' => now(),
                ], $trozo));
            }
            $this->ajustar($complexId, ['cutoff_date' => $corte, 'uploaded_by' => $quien, 'uploaded_at' => now()]);

            $vecinos = $this->quienesLaVen($complexId)->whereExists(fn ($b) => $b->from('complex_balances as b')
                ->whereColumn('b.complex_unit_id', 'm.complex_unit_id')->where('b.amount', '>', 0))
                ->distinct()->pluck('m.user_id')->map(fn ($id) => (int) $id)->all();
            if ($vecinos !== []) {
                // Sin cifras: el aviso sale en la pantalla bloqueada.
                AvisarAlConjunto::dispatch($vecinos, 'cartera_actualizada', 'La administración actualizó el estado de cuenta de tu apartamento.', ['complex_id' => $complexId])->afterCommit();
            }
        });
    }

    public function retirar(int $complexId): void
    {
        DB::transaction(function () use ($complexId) {
            DB::table('complex_balances')->where('complex_id', $complexId)->delete();
            $this->ajustar($complexId, ['cutoff_date' => null, 'uploaded_by' => null, 'uploaded_at' => null]);
        });
    }

    public function dejarVerALosArrendatarios(int $complexId, bool $si): void
    {
        $this->ajustar($complexId, ['tenants_can_see' => $si]);
    }

    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function lista(int $complexId, array $f): array
    {
        $porPagina = (int) ($f['por_pagina'] ?? 25);
        $q = DB::table('complex_balances as b')->join('complex_units as u', 'u.id', '=', 'b.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')->where('b.complex_id', $complexId)
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->groupBy('u.id', 't.code', 'u.unit_code')
            ->when(($f['saldo'] ?? null) === 'con', fn ($w) => $w->havingRaw('sum(b.amount) > 0'))
            ->when(($f['saldo'] ?? null) === 'sin', fn ($w) => $w->havingRaw('sum(b.amount) = 0'))
            ->select(['u.id', 't.code as tower', 'u.unit_code'])->selectRaw('sum(b.amount) as total');
        $total = DB::query()->fromSub($q, 'x')->count();
        $pagina = (int) ($f['pagina'] ?? 1);
        $unidades = $q->orderByRaw('length(t.code), t.code, length(u.unit_code), u.unit_code')->forPage($pagina, $porPagina)->get();
        $renglones = DB::table('complex_balances')->whereIn('complex_unit_id', $unidades->pluck('id'))->orderBy('period')->orderBy('concept')->get()->groupBy('complex_unit_id');
        $t = DB::query()->fromSub(DB::table('complex_balances')->where('complex_id', $complexId)->groupBy('complex_unit_id')->selectRaw('sum(amount) as s'), 'x')
            ->selectRaw('count(*) as apartamentos, count(*) filter (where s > 0) as con_saldo, coalesce(sum(s), 0) as total')->first();
        $hoja = ComplexBalanceSheet::find($complexId);

        return [
            'data' => $unidades->map(fn ($u) => [
                'id' => (int) $u->id, 'tower' => $u->tower, 'apartment' => $u->unit_code, 'total' => (float) $u->total,
                'items' => $renglones->get($u->id, collect())->map(self::renglon(...))->values()->all(),
            ])->values()->all(),
            'corte' => $hoja?->cutoff_date?->toDateString(), 'subida' => $hoja?->uploaded_at?->toIso8601String(),
            'arrendatarios_la_ven' => (bool) $hoja?->tenants_can_see,
            'totales' => ['apartamentos' => (int) $t->apartamentos, 'con_saldo' => (int) $t->con_saldo, 'total' => (float) $t->total],
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    /** @return array<string, mixed> */
    public function delVecino(MiResidencia $r, int $quien): array
    {
        $puede = $this->quienesLaVen($r->complexId)->where('m.user_id', $quien)->where('m.complex_unit_id', $r->unidadId)->exists();
        if (! $puede) {
            return ['puede_verla' => false, 'corte' => null, 'total' => 0, 'items' => [], 'reportado' => false];
        }
        $items = DB::table('complex_balances')->where('complex_id', $r->complexId)->where('complex_unit_id', $r->unidadId)->orderBy('period')->orderBy('concept')->get();

        return [
            'puede_verla' => true, 'corte' => ComplexBalanceSheet::find($r->complexId)?->cutoff_date?->toDateString(),
            'total' => (float) $items->sum('amount'), 'items' => $items->map(self::renglon(...))->values()->all(),
            // Sin renglones no es lo mismo que estar al día: el archivo no lo traía.
            'reportado' => $items->isNotEmpty(),
        ];
    }

    // La única regla de quién la ve: propietario ya revisado, o todos si la administración lo permite.
    private function quienesLaVen(int $complexId): Builder
    {
        $todos = (bool) ComplexBalanceSheet::find($complexId)?->tenants_can_see;

        return DB::table('complex_unit_memberships as m')->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->where('u.complex_id', $complexId)->whereNull('m.ended_at')->where('m.confirmation_status', ComplexUnitMembership::CONFIRMADA)
            ->when(! $todos, fn ($q) => $q->whereExists(fn ($c) => $c->from('complex_censuses as c')->whereColumn('c.complex_unit_id', 'm.complex_unit_id')
                ->where('c.tenure', ComplexCensus::PROPIETARIO)
                // Quien llegó después de esa revisión pudo ser el nuevo arrendatario.
                ->whereColumn('c.owner_verified_at', '>=', 'm.started_at')));
    }

    /** @return array{torres: array<string, array<string, true>>, tope_torres: int|null, tope_aptos: int|null} */
    private function catalogo(int $complexId): array
    {
        $forma = DB::table('residential_complexes')->where('id', $complexId)->first(['towers_count', 'apartments_per_tower']);
        $torres = DB::table('complex_towers')->where('complex_id', $complexId)->pluck('code', 'id')->map(fn ($c) => (string) $c);
        $mapa = $torres->mapWithKeys(fn ($c) => ["t{$c}" => []])->all();
        foreach (DB::table('complex_units')->where('complex_id', $complexId)->get(['tower_id', 'unit_code']) as $u) {
            $mapa['t'.$torres[$u->tower_id]]["u{$u->unit_code}"] = true;
        }

        return ['torres' => $mapa, 'tope_torres' => ((int) ($forma->towers_count ?? 0)) ?: null, 'tope_aptos' => ((int) ($forma->apartments_per_tower ?? 0)) ?: null];
    }

    // El apartamento que aún no conocemos se acepta mientras quepa en lo que el conjunto declaró.
    /** @param  array{torres: array<string, array<string, true>>, tope_torres: int|null, tope_aptos: int|null}  $c */
    private function noCabe(array &$c, string $torre, string $apto, int &$nuevos): ?string
    {
        $t = "t{$torre}";
        if (! isset($c['torres'][$t])) {
            $fuera = $c['tope_torres'] !== null && (count($c['torres']) >= $c['tope_torres'] || (ctype_digit($torre) && (int) $torre > $c['tope_torres']));
            if ($fuera) {
                return "La torre {$torre} no existe en el conjunto.";
            }
            $c['torres'][$t] = [];
        }
        if (isset($c['torres'][$t]["u{$apto}"])) {
            return null;
        }
        if ($c['tope_aptos'] !== null && count($c['torres'][$t]) >= $c['tope_aptos']) {
            return "El apartamento {$apto} no existe en la torre {$torre}.";
        }
        $c['torres'][$t]["u{$apto}"] = true;
        $nuevos++;

        return null;
    }

    /**
     * @param  list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>  $filas
     * @param  list<array{fila: int, motivo: string}>  $errores
     * @return array{filas: list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>, errores: list<array{fila: int, motivo: string}>, resumen: array<string, mixed>}
     */
    private function revisado(array $filas, array $errores, int $nuevos): array
    {
        $aptos = collect($filas)->groupBy(fn ($f) => "{$f['torre']}|{$f['apartamento']}");

        return ['filas' => $filas, 'errores' => array_slice($errores, 0, self::TOPE_ERRORES), 'resumen' => [
            'filas_buenas' => count($filas), 'filas_con_error' => count($errores), 'apartamentos' => $aptos->count(), 'apartamentos_nuevos' => $nuevos,
            'con_saldo' => $aptos->filter(fn ($g) => $g->sum('saldo') > 0)->count(), 'total' => round((float) collect($filas)->sum('saldo'), 2),
        ]];
    }

    /** @param  array<string, mixed>  $cambio */
    private function ajustar(int $complexId, array $cambio): void
    {
        ComplexBalanceSheet::updateOrCreate(['complex_id' => $complexId], $cambio);
    }

    /** @return array{concept: string, period: string, amount: float} */
    private static function renglon(object $b): array
    {
        return ['concept' => (string) $b->concept, 'period' => Carbon::parse($b->period)->format('Y-m'), 'amount' => (float) $b->amount];
    }

    private static function texto(mixed $v): string
    {
        // Excel guarda «101» como 101.0: así no sale «1010» al quitar el punto.
        return trim(is_float($v) && floor($v) === $v ? (string) (int) $v : (string) $v);
    }
}
