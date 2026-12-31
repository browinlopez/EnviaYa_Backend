<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Imports\FilasDeCartera;
use App\Jobs\AvisarAlConjunto;
use App\Jobs\ProcesarCartera;
use App\Models\Conjunto\ComplexBalance;
use App\Models\Conjunto\ComplexBalanceSetting;
use App\Models\Conjunto\ComplexBalanceSheet;
use App\Models\Conjunto\ComplexBalanceUpload;
use App\Models\Conjunto\ComplexCharge;
use App\Models\Conjunto\ComplexPaymentSetting;
use App\Models\Conjunto\ComplexUnitMembership;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

// El estado de cuenta que lleva la administración. Lo que cobra el sistema y los pagos van aparte.
final class CarteraDelConjunto
{
    public const TOPE_FILAS = 5000;

    // En pantalla; el Excel para corregir las trae todas.
    private const ERRORES_A_LA_VISTA = 100;

    private const CARPETA = 'cartera-por-cargar';

    private const TOPE_VALOR = 1_000_000_000;

    // El único concepto que admite un valor negativo.
    private const A_FAVOR = 'Saldo a favor';

    public function __construct(private readonly FilasDeCartera $lector, private readonly UnidadDelConjunto $unidades, private readonly ModulosDelConjunto $modulos) {}

    // La administración sigue trabajando: el archivo se revisa en la cola.
    public function recibir(int $complexId, int $quien, UploadedFile $archivo, ?string $corte): ComplexBalanceUpload
    {
        if ($corte === null && $this->vigente($complexId) === null) {
            throw new DomainException('Aún no hay una cartera a la cual agregarle. Escoge «Corte nuevo».');
        }
        // La librería reconoce el formato por la extensión.
        $ruta = $archivo->storeAs(self::CARPETA, Str::uuid().'.'.strtolower($archivo->getClientOriginalExtension()), 'local');
        $carga = ComplexBalanceUpload::create([
            'complex_id' => $complexId, 'cutoff_date' => $corte, 'adds_to_current' => $corte === null, 'path' => $ruta, 'errors' => [],
            'status' => ComplexBalanceUpload::PROCESANDO, 'file_name' => Str::limit($archivo->getClientOriginalName(), 190, ''), 'created_by' => $quien,
        ]);
        ProcesarCartera::dispatch($carga->id);

        return $carga;
    }

    // Lo bueno entra; lo malo queda con su número y su motivo. El archivo se borra siempre.
    public function procesar(ComplexBalanceUpload $carga): void
    {
        try {
            $r = $this->revisar($carga->complex_id, Storage::disk('local')->path((string) $carga->path));
        } catch (Throwable $e) {
            report($e);
            $this->fallo($carga, 'No pudimos leer el archivo. Guárdalo como Excel (.xlsx) y prueba otra vez.');

            return;
        }
        if ($r['filas'] === []) {
            $this->fallo($carga, $r['problema'] ?? 'Ninguna fila sirvió. Tu cartera sigue como estaba.', $r['errores']);

            return;
        }

        $corte = DB::transaction(function () use ($carga, $r) {
            $this->candado($carga->complex_id);
            $corte = $carga->adds_to_current ? $this->vigente($carga->complex_id) : null;
            $corte ??= $this->abrirCorte($carga->complex_id, $carga->created_by, ($carga->cutoff_date ?? now())->toDateString(), ComplexBalanceSheet::EXCEL);
            $unidades = $this->escribir($corte, $r['filas']);
            // Las filas malas de cargas anteriores ya no sirven: son deudas de gente, no se acumulan.
            ComplexBalanceUpload::where('complex_id', $carga->complex_id)->whereKeyNot($carga->id)->update(['errors' => []]);
            $this->terminar($carga, ComplexBalanceUpload::LISTA, null, $r['errores'], count($r['filas']), $corte->id);
            $this->avisarALosVecinos($carga->complex_id, $corte->id, $unidades);

            return $corte;
        });
        $buenas = count($r['filas']);
        $malas = count($r['errores']);
        $this->avisarAQuienLaSubio($carga, ($buenas === 1 ? 'Se cargó 1 fila' : "Se cargaron {$buenas} filas").match (true) {
            $malas === 0 => ' y todas quedaron bien.',
            $malas === 1 => ' y 1 quedó por corregir.',
            default => " y {$malas} quedaron por corregir.",
        }, $corte->id);
    }

    /** @param  list<array<string, mixed>>  $errores */
    public function fallo(ComplexBalanceUpload $carga, string $porQue, array $errores = []): void
    {
        $this->terminar($carga, ComplexBalanceUpload::FALLIDA, $porQue, $errores);
        $this->avisarAQuienLaSubio($carga, $porQue);
    }

    public function carga(int $complexId, int $id): ?ComplexBalanceUpload
    {
        return ComplexBalanceUpload::where('complex_id', $complexId)->whereKey($id)->first();
    }

    // Si el servidor se cayó a mitad de una carga, el archivo no se queda para siempre.
    public function olvidarArchivos(): int
    {
        $disco = Storage::disk('local');
        $viejos = array_filter($disco->files(self::CARPETA), fn ($f) => $disco->lastModified($f) < now()->subDay()->getTimestamp());
        $disco->delete($viejos);

        return count($viejos);
    }

    /** @return array<string, mixed>|null */
    public static function fichaDeLaCarga(?ComplexBalanceUpload $c): ?array
    {
        if ($c === null) {
            return null;
        }
        // Sin noticias en 15 minutos: el trabajador se cayó y no alcanzó a decirlo.
        $seCayo = $c->status === ComplexBalanceUpload::PROCESANDO && $c->created_at->lt(now()->subMinutes(15));

        return [
            'id' => $c->id, 'archivo' => $c->file_name, 'estado' => $seCayo ? ComplexBalanceUpload::FALLIDA : $c->status,
            'mensaje' => $seCayo ? 'La carga se interrumpió. Sube el archivo otra vez.' : $c->message,
            'cargadas' => $c->rows_ok, 'por_corregir' => $c->rows_bad, 'errores' => array_slice($c->errors, 0, self::ERRORES_A_LA_VISTA),
            'subida' => $c->created_at->toIso8601String(),
        ];
    }

    /** @param  array<string, mixed>  $datos */
    public function agregar(int $complexId, int $quien, array $datos): void
    {
        $fila = $this->filaAMano($datos);
        DB::transaction(function () use ($complexId, $quien, $datos, $fila) {
            $this->candado($complexId);
            $catalogo = $this->catalogo($complexId);
            $nuevos = 0;
            $torre = UnidadDelConjunto::codigoDeTorre((string) $datos['torre']);
            $apto = UnidadDelConjunto::codigoDeApartamento((string) $datos['apartamento']);
            $motivo = $torre === null || $apto === null ? 'Escribe la torre y el apartamento.' : $this->noCabe($catalogo, $torre, $apto, $nuevos);
            if ($motivo !== null) {
                throw new DomainException($motivo);
            }
            $corte = $this->vigente($complexId) ?? $this->abrirCorte($complexId, $quien, now('America/Bogota')->toDateString(), ComplexBalanceSheet::A_MANO);
            $unidad = (int) $this->unidades->buscarOCrear($complexId, $torre, $apto);
            $this->queNoSeRepita($corte->id, $unidad, $fila);
            ComplexBalance::create(['sheet_id' => $corte->id, 'complex_unit_id' => $unidad] + $fila);
        });
    }

    /** @param  array<string, mixed>  $datos */
    public function corregir(int $complexId, int $id, array $datos): bool
    {
        $fila = $this->filaAMano($datos);

        return $this->conElRenglon($complexId, $id, function (ComplexBalance $b) use ($fila) {
            $this->queNoSeRepita($b->sheet_id, $b->complex_unit_id, $fila, $b->id);
            $b->update($fila);
        });
    }

    public function quitar(int $complexId, int $id): bool
    {
        return $this->conElRenglon($complexId, $id, fn (ComplexBalance $b) => $b->update(['ended_at' => now()]));
    }

    // Para quien la lleva a mano: empieza vacío o con lo que se debía a esa fecha.
    public function empezarCorte(int $complexId, int $quien, string $fecha, bool $copiar): ComplexBalanceSheet
    {
        return DB::transaction(function () use ($complexId, $quien, $fecha, $copiar) {
            $this->candado($complexId);
            $anterior = $this->vigente($complexId);
            if ($copiar && $anterior !== null && $fecha < $anterior->cutoff_date->toDateString()) {
                throw new DomainException('Para copiar la cartera, el corte nuevo no puede ser anterior al vigente.');
            }
            $filas = $copiar && $anterior !== null ? $this->loQueQueda($complexId, $anterior, $fecha) : [];
            $corte = $this->abrirCorte($complexId, $quien, $fecha, ComplexBalanceSheet::A_MANO);
            foreach (array_chunk($filas, 500) as $trozo) {
                DB::table('complex_balances')->insert(array_map(fn ($f) => ['sheet_id' => $corte->id] + $f, $trozo));
            }

            return $corte;
        });
    }

    // Se subió el archivo que no era: vuelve a valer uno anterior.
    public function usarCorte(int $complexId, int $id): ?ComplexBalanceSheet
    {
        return DB::transaction(function () use ($complexId, $id) {
            $this->candado($complexId);
            $corte = ComplexBalanceSheet::where('complex_id', $complexId)->whereKey($id)->first();
            if ($corte !== null && ! $corte->is_current) {
                $this->vigente($complexId)?->update(['is_current' => false]);
                $corte->update(['is_current' => true]);
            }

            return $corte;
        });
    }

    public function retirar(int $complexId): void
    {
        DB::transaction(function () use ($complexId) {
            $this->candado($complexId);
            $this->vigente($complexId)?->update(['is_current' => false]);
        });
    }

    public function dejarVerALosArrendatarios(int $complexId, bool $si): void
    {
        ComplexBalanceSetting::updateOrCreate(['complex_id' => $complexId], ['tenants_can_see' => $si]);
    }

    /** @return list<array<string, mixed>> */
    public function cortes(int $complexId): array
    {
        return DB::table('complex_balance_sheets as s')->leftJoin('users as p', 'p.id', '=', 's.created_by')
            ->leftJoinSub(DB::table('complex_balances')->whereNull('ended_at')->groupBy('sheet_id')
                ->selectRaw('sheet_id, count(distinct complex_unit_id) as aptos, sum(amount) as total'), 'b', 'b.sheet_id', '=', 's.id')
            ->where('s.complex_id', $complexId)->orderByDesc('s.id')->limit(120)
            ->get(['s.id', 's.cutoff_date', 's.source', 's.is_current', 's.created_at', 'p.name', 'b.aptos', 'b.total'])
            ->map(fn ($s) => [
                'id' => (int) $s->id, 'corte' => Carbon::parse($s->cutoff_date)->toDateString(), 'origen' => $s->source, 'vigente' => (bool) $s->is_current,
                'creado' => Carbon::parse($s->created_at)->toIso8601String(), 'por' => $s->name,
                'apartamentos' => (int) $s->aptos, 'total' => (float) $s->total,
            ])->values()->all();
    }

    // Con `corte` se abre uno anterior; sin él, el vigente.
    /**
     * @param  array<string, mixed>  $f
     * @return array<string, mixed>
     */
    public function lista(int $complexId, array $f): array
    {
        $porPagina = (int) ($f['por_pagina'] ?? 25);
        $pagina = (int) ($f['pagina'] ?? 1);
        $corte = isset($f['corte']) ? ComplexBalanceSheet::where('complex_id', $complexId)->whereKey((int) $f['corte'])->first() : $this->vigente($complexId);
        // Los cobros y los pagos solo mueven el corte vigente: el histórico se mira como quedó.
        $renglones = fn () => CobrosDelConjunto::renglones($complexId, $corte, $corte->is_current ?? false);
        $pagos = $corte?->is_current ? $this->pagos($complexId, $corte) : DB::table('complex_payments')->whereRaw('false')->selectRaw('complex_unit_id, amount as pagado');
        $debe = 'sum(b.amount) - coalesce(max(p.pagado), 0)';
        $q = $renglones()->leftJoinSub($pagos, 'p', 'p.complex_unit_id', '=', 'b.complex_unit_id')->join('complex_units as u', 'u.id', '=', 'b.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->when($f['torre'] ?? null, fn ($w, $x) => $w->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $x)))
            ->when($f['apartamento'] ?? null, fn ($w, $x) => $w->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $x)))
            ->groupBy('u.id', 't.code', 'u.unit_code')
            ->when(($f['saldo'] ?? null) === 'con', fn ($w) => $w->havingRaw("{$debe} > 0"))
            ->when(($f['saldo'] ?? null) === 'sin', fn ($w) => $w->havingRaw("{$debe} <= 0"))
            ->select(['u.id', 't.code as tower', 'u.unit_code'])->selectRaw("sum(b.amount) as total, coalesce(max(p.pagado), 0) as pagado, {$debe} as saldo");
        $total = DB::query()->fromSub($q, 'x')->count();
        $unidades = $q->orderByRaw('length(t.code), t.code, length(u.unit_code), u.unit_code')->forPage($pagina, $porPagina)->get();
        $de = $renglones()->whereIn('b.complex_unit_id', $unidades->pluck('id'))->orderBy('b.period')->orderBy('b.concept')->get()->groupBy('complex_unit_id');
        $t = DB::query()->fromSub($renglones()->leftJoinSub($pagos, 'p', 'p.complex_unit_id', '=', 'b.complex_unit_id')->groupBy('b.complex_unit_id')->selectRaw("greatest({$debe}, 0) as s"), 'x')
            ->selectRaw('count(*) as apartamentos, count(*) filter (where s > 0) as con_saldo, coalesce(sum(s), 0) as total')->first();

        return [
            'data' => $unidades->map(fn ($u) => [
                'id' => (int) $u->id, 'tower' => $u->tower, 'apartment' => $u->unit_code, 'total' => (float) $u->total,
                'pagado' => (float) $u->pagado, 'saldo' => (float) $u->saldo,
                'items' => $de->get($u->id, collect())->map(fn ($b) => [
                    'id' => $b->id === null ? null : (int) $b->id, 'charge_id' => $b->charge_id === null ? null : (int) $b->charge_id, 'kind' => $b->kind,
                ] + self::renglon($b))->values()->all(),
            ])->values()->all(),
            'corte' => $corte === null ? null : [
                'id' => $corte->id, 'fecha' => $corte->cutoff_date->toDateString(), 'origen' => $corte->source, 'vigente' => $corte->is_current,
            ],
            'carga' => self::fichaDeLaCarga(ComplexBalanceUpload::where('complex_id', $complexId)->orderByDesc('id')->first()),
            'arrendatarios_la_ven' => $this->laVenLosArrendatarios($complexId),
            'totales' => ['apartamentos' => (int) $t->apartamentos, 'con_saldo' => (int) $t->con_saldo, 'total' => (float) $t->total],
            'meta' => ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))],
        ];
    }

    public function laVe(MiResidencia $r, int $quien): bool
    {
        return $this->quienesLaVen($r->complexId)->where('m.user_id', $quien)->where('m.complex_unit_id', $r->unidadId)->exists();
    }

    /** @return list<int> */
    public function quienesLaVenEn(int $complexId, int $unidadId): array
    {
        return $this->quienesLaVenPorUnidad($complexId, [$unidadId])[$unidadId] ?? [];
    }

    /**
     * @param  list<int>|null  $unidades
     * @return array<int, list<int>>
     */
    public function quienesLaVenPorUnidad(int $complexId, ?array $unidades = null): array
    {
        return $this->quienesLaVen($complexId)->when($unidades !== null, fn ($q) => $q->whereIn('m.complex_unit_id', $unidades))
            ->distinct()->get(['m.complex_unit_id', 'm.user_id'])->groupBy('complex_unit_id')
            ->map(fn ($g) => array_values($g->pluck('user_id')->map(fn ($id) => (int) $id)->all()))->all();
    }

    // Lo que debe hoy cada apartamento que trae el corte vigente, ya con los pagos confirmados.
    /** @return array<int, float> */
    public function saldos(int $complexId): array
    {
        $corte = $this->vigente($complexId);
        if ($corte === null) {
            return [];
        }

        return CobrosDelConjunto::renglones($complexId, $corte)
            ->leftJoinSub($this->pagos($complexId, $corte), 'p', 'p.complex_unit_id', '=', 'b.complex_unit_id')
            ->groupBy('b.complex_unit_id')->selectRaw('b.complex_unit_id, sum(b.amount) - coalesce(max(p.pagado), 0) as saldo')
            ->pluck('saldo', 'complex_unit_id')->map(fn ($s) => (float) $s)->all();
    }

    // Quién está en mora: la cuota de este mes no cuenta mientras no venza.
    /** @return array<int, float> */
    public function vencidos(int $complexId): array
    {
        $hoy = CarbonImmutable::now((string) config('app.timezone'));
        $vence = min(ComplexPaymentSetting::de($complexId)->due_day ?? $hoy->daysInMonth, $hoy->daysInMonth);
        $alDia = $hoy->day > $vence ? collect() : DB::table('complex_charges')->where('complex_id', $complexId)->whereNull('voided_at')
            ->whereIn('kind', [ComplexCharge::CUOTA, ComplexCharge::FIJO])->where('period', $hoy->startOfMonth()->toDateString())
            ->groupBy('complex_unit_id')->selectRaw('complex_unit_id, sum(amount) as valor')->pluck('valor', 'complex_unit_id');

        return array_filter(collect($this->saldos($complexId))->map(fn ($s, $u) => $s - (float) ($alDia[$u] ?? 0))->all(), fn ($s) => $s > 0);
    }

    // La primera cuota automática puede llegar a un conjunto que nunca subió cartera.
    public function queHayaCorte(int $complexId, ?int $quien, string $fecha): void
    {
        if ($this->vigente($complexId) === null) {
            $this->abrirCorte($complexId, $quien, $fecha, ComplexBalanceSheet::A_MANO);
        }
    }

    public function laRetiraron(int $complexId): bool
    {
        return $this->vigente($complexId) === null && ComplexBalanceSheet::where('complex_id', $complexId)->exists();
    }

    // El Excel de ese mes ya trae la cuota: cobrarla otra vez la duplicaría en todo el conjunto.
    public function yaTraeLaCuota(int $complexId, string $mes): bool
    {
        return DB::table('complex_balances')->where('sheet_id', $this->vigente($complexId)->id ?? 0)->whereNull('ended_at')
            ->where('period', '>=', $mes)->whereRaw("concept ~* 'admin|cuota|expensa'")->exists();
    }

    // Para anotar un pago a mano: el apartamento tiene que caber en lo que declaró el conjunto.
    public function queQuepa(int $complexId, string $torre, string $apto): void
    {
        $catalogo = $this->catalogo($complexId);
        $nuevos = 0;
        [$t, $a] = [UnidadDelConjunto::codigoDeTorre($torre), UnidadDelConjunto::codigoDeApartamento($apto)];
        $motivo = $t === null || $a === null ? 'Escribe la torre y el apartamento.' : $this->noCabe($catalogo, $t, $a, $nuevos);
        if ($motivo !== null) {
            throw new DomainException($motivo);
        }
    }

    /** @return array{puede_verla: bool, corte: string|null, total: float, pagado: float, saldo: float, items: list<array{concept: string, period: string, amount: float}>, reportado: bool} */
    public function delVecino(MiResidencia $r, int $quien): array
    {
        if (! $this->laVe($r, $quien)) {
            return ['puede_verla' => false, 'corte' => null, 'total' => 0.0, 'pagado' => 0.0, 'saldo' => 0.0, 'items' => [], 'reportado' => false];
        }
        $corte = $this->vigente($r->complexId);
        $items = CobrosDelConjunto::renglones($r->complexId, $corte, $corte !== null)
            ->where('complex_unit_id', $r->unidadId)->orderBy('period')->orderBy('concept')->get();
        $total = (float) $items->sum('amount');
        $pagado = $corte === null ? 0.0 : (float) ($this->pagos($r->complexId, $corte)->where('complex_unit_id', $r->unidadId)->first()->pagado ?? 0);

        return [
            'puede_verla' => true, 'corte' => $corte?->cutoff_date->toDateString(),
            'total' => $total, 'pagado' => $pagado, 'saldo' => $total - $pagado, 'items' => $items->map(self::renglon(...))->values()->all(),
            // Sin renglones no es lo mismo que estar al día: la cartera no lo traía.
            'reportado' => $items->isNotEmpty(),
        ];
    }

    /**
     * @return array{filas: list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>, errores: list<array<string, mixed>>, problema: string|null}
     */
    private function revisar(int $complexId, string $ruta): array
    {
        $crudas = $this->lector->leer($ruta);
        $faltan = $crudas === [] ? [] : array_diff(FilasDeCartera::COLUMNAS, array_keys((array) reset($crudas)));
        if ($crudas === [] || $faltan !== [] || count($crudas) > self::TOPE_FILAS) {
            return ['filas' => [], 'errores' => [], 'problema' => match (true) {
                $crudas === [] => 'El archivo no tiene filas.',
                $faltan !== [] => 'Falta la columna '.implode(', ', $faltan).'. Usa la plantilla.',
                default => 'El archivo pasa de '.number_format(self::TOPE_FILAS, 0, ',', '.').' filas.',
            }];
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
                $llave = implode('|', [$torre, $apto, Str::lower($concepto), $periodo]);
                $motivo = isset($vistas[$llave]) ? "Es igual a la fila {$vistas[$llave]}: mismo apartamento, concepto y periodo." : $this->noCabe($catalogo, (string) $torre, (string) $apto, $nuevos);
                $vistas[$llave] ??= $n;
            }
            if ($motivo !== null) {
                $errores[] = ['fila' => $n, 'motivo' => $motivo] + array_map(fn ($v) => Str::limit(self::texto($v), 120, ''), $cruda);

                continue;
            }
            $filas[] = ['torre' => (string) $torre, 'apartamento' => (string) $apto, 'concepto' => $concepto, 'periodo' => (string) $periodo, 'saldo' => (float) $saldo];
        }

        return ['filas' => $filas, 'errores' => $errores, 'problema' => null];
    }

    // Lo que ya estaba con el mismo concepto y periodo se corrige; lo demás se agrega.
    /**
     * @param  list<array{torre: string, apartamento: string, concepto: string, periodo: string, saldo: float}>  $filas
     * @return list<int>
     */
    private function escribir(ComplexBalanceSheet $corte, array $filas): array
    {
        $unidad = [];
        foreach ($filas as $f) {
            $unidad["{$f['torre']}|{$f['apartamento']}"] ??= (int) $this->unidades->buscarOCrear($corte->complex_id, $f['torre'], $f['apartamento']);
        }
        foreach (array_chunk($filas, 500) as $trozo) {
            $valores = implode(',', array_fill(0, count($trozo), '(?::bigint, ?::bigint, ?, ?::date, ?::numeric)'));
            $datos = [];
            foreach ($trozo as $f) {
                array_push($datos, $corte->id, $unidad["{$f['torre']}|{$f['apartamento']}"], $f['concepto'], $f['periodo'], $f['saldo']);
            }
            DB::insert("INSERT INTO complex_balances (sheet_id, complex_unit_id, concept, period, amount) VALUES {$valores}
                ON CONFLICT (sheet_id, complex_unit_id, lower(concept), period) WHERE ended_at IS NULL
                DO UPDATE SET amount = excluded.amount, updated_at = now()", $datos);
        }

        return array_values(array_unique($unidad));
    }

    // Lo pagado cubre primero intereses y multas, y luego lo más viejo. Lo que sobra queda a favor.
    /** @return list<array{complex_unit_id: int, concept: string, period: string, amount: float}> */
    private function loQueQueda(int $complexId, ComplexBalanceSheet $corte, string $hasta): array
    {
        $pagos = $this->pagos($complexId, $corte)->where('paid_on', '<=', $hasta)->pluck('pagado', 'complex_unit_id');
        $filas = [];
        foreach (CobrosDelConjunto::renglones($complexId, $corte, hasta: $hasta)->get()->groupBy('complex_unit_id') as $unidad => $items) {
            $paga = (float) ($pagos[$unidad] ?? 0) - (float) $items->where('amount', '<', 0)->sum('amount');
            $quedan = [];
            foreach ($items->where('amount', '>=', 0)->sortBy(fn ($i) => (in_array($i->kind, ComplexCharge::ACCESORIOS, true) ? '0' : '1').$i->period) as $i) {
                $cubre = min($paga, (float) $i->amount);
                $paga = round($paga - $cubre, 2);
                $llave = Str::lower((string) $i->concept).'|'.$i->period;
                $quedan[$llave] ??= ['complex_unit_id' => (int) $unidad, 'concept' => (string) $i->concept, 'period' => (string) $i->period, 'amount' => 0.0];
                $quedan[$llave]['amount'] = round($quedan[$llave]['amount'] + (float) $i->amount - $cubre, 2);
            }
            if ($paga > 0) {
                $quedan[] = ['complex_unit_id' => (int) $unidad, 'concept' => self::A_FAVOR, 'period' => substr($hasta, 0, 7).'-01', 'amount' => -$paga];
            }
            // Un renglón en cero dice que está al día; sin ninguno, que la cartera no lo trae.
            $vivos = array_filter($quedan, fn ($f) => $f['amount'] != 0.0);
            array_push($filas, ...array_values($vivos !== [] ? $vivos : array_slice($quedan, -1)));
        }

        return $filas;
    }

    // Con el recaudo apagado no cuenta ninguno: la cartera queda como la subió la administración.
    private function pagos(int $complexId, ComplexBalanceSheet $corte): Builder
    {
        return RecaudoDelConjunto::pagadoDespuesDe($complexId, $corte->cutoff_date->toDateString())
            ->when(! $this->modulos->prendido($complexId, ModulosDelConjunto::RECAUDO), fn ($q) => $q->whereRaw('false'));
    }

    private function vigente(int $complexId): ?ComplexBalanceSheet
    {
        return ComplexBalanceSheet::where('complex_id', $complexId)->where('is_current', true)->first();
    }

    // Todo lo que cambia la cartera pasa por aquí: nunca quedan dos cortes vigentes.
    private function candado(int $complexId): void
    {
        DB::table('residential_complexes')->where('id', $complexId)->lockForUpdate()->first(['id']);
    }

    private function abrirCorte(int $complexId, ?int $quien, string $fecha, string $origen): ComplexBalanceSheet
    {
        $this->vigente($complexId)?->update(['is_current' => false]);

        return ComplexBalanceSheet::create(['complex_id' => $complexId, 'cutoff_date' => $fecha, 'source' => $origen, 'is_current' => true, 'created_by' => $quien]);
    }

    /**
     * @param  array<string, mixed>  $datos
     * @return array{concept: string, period: string, amount: float}
     */
    private function filaAMano(array $datos): array
    {
        return ['concept' => Str::squish((string) $datos['concepto']), 'period' => $datos['periodo'].'-01', 'amount' => round((float) $datos['saldo'], 2)];
    }

    /** @param  array{concept: string, period: string, amount: float}  $fila */
    private function queNoSeRepita(int $corte, int $unidad, array $fila, ?int $menos = null): void
    {
        $hay = DB::table('complex_balances')->where('sheet_id', $corte)->where('complex_unit_id', $unidad)->whereNull('ended_at')
            ->whereRaw('lower(concept) = lower(?)', [$fila['concept']])->where('period', $fila['period'])
            ->when($menos, fn ($q) => $q->where('id', '<>', $menos))->exists();
        if ($hay) {
            throw new DomainException('Ese apartamento ya tiene ese concepto en ese mes. Corrige el que está.');
        }
    }

    /** @param  callable(ComplexBalance): mixed  $hacer */
    private function conElRenglon(int $complexId, int $id, callable $hacer): bool
    {
        return DB::transaction(function () use ($complexId, $id, $hacer) {
            $this->candado($complexId);
            // Solo los del corte vigente: el histórico no se corrige.
            $b = ComplexBalance::whereKey($id)->whereNull('ended_at')->where('sheet_id', $this->vigente($complexId)->id ?? 0)->first();
            if ($b === null) {
                return false;
            }
            $hacer($b);

            return true;
        });
    }

    /** @param  list<array<string, mixed>>  $errores */
    private function terminar(ComplexBalanceUpload $carga, string $estado, ?string $mensaje, array $errores, int $buenas = 0, ?int $corte = null): void
    {
        Storage::disk('local')->delete((string) $carga->path);
        $carga->update([
            'status' => $estado, 'message' => $mensaje, 'errors' => $errores, 'rows_ok' => $buenas, 'rows_bad' => count($errores),
            'sheet_id' => $corte, 'path' => null, 'finished_at' => now(),
        ]);
    }

    private function avisarAQuienLaSubio(ComplexBalanceUpload $carga, string $mensaje, ?int $corte = null): void
    {
        if ($carga->created_by !== null) {
            AvisarAlConjunto::dispatch([$carga->created_by], 'cartera_cargada', $mensaje, ['complex_id' => $carga->complex_id, 'sheet_id' => $corte]);
        }
    }

    /** @param  list<int>  $unidades */
    private function avisarALosVecinos(int $complexId, int $corte, array $unidades): void
    {
        $vecinos = $this->quienesLaVen($complexId)->whereIn('m.complex_unit_id', $unidades)
            ->whereExists(fn ($b) => $b->from('complex_balances as b')->whereColumn('b.complex_unit_id', 'm.complex_unit_id')
                ->where('b.sheet_id', $corte)->whereNull('b.ended_at')->where('b.amount', '>', 0))
            ->distinct()->pluck('m.user_id')->map(fn ($id) => (int) $id)->all();
        if ($vecinos !== []) {
            // Sin cifras: el aviso sale en la pantalla bloqueada.
            AvisarAlConjunto::dispatch($vecinos, 'cartera_actualizada', 'La administración actualizó el estado de cuenta de tu apartamento.', ['complex_id' => $complexId])->afterCommit();
        }
    }

    private function laVenLosArrendatarios(int $complexId): bool
    {
        return (bool) ComplexBalanceSetting::find($complexId)?->tenants_can_see;
    }

    // La única regla de quién la ve: propietario ya revisado, o todos si la administración lo permite.
    private function quienesLaVen(int $complexId): Builder
    {
        return DB::table('complex_unit_memberships as m')->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->where('u.complex_id', $complexId)->whereNull('m.ended_at')->where('m.confirmation_status', ComplexUnitMembership::CONFIRMADA)
            ->when(! $this->laVenLosArrendatarios($complexId), fn ($q) => PropietariosDelConjunto::soloDuenos($q));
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
