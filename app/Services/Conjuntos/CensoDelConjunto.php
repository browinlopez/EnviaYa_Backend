<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexCensusSetting;
use App\Models\Conjunto\ComplexPet;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\ComplexVehicle;
use App\Models\Conjunto\RegistroDeVisita;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// El vecino lo llena y la administración lo revisa. Al mudarse se desactiva; no se borra.
final class CensoDelConjunto
{
    // Lo más que un conjunto puede permitir; el de cada uno sale de sus ajustes.
    public const TOPE = 20;

    // Lo que se conserva el censo de quien cerró su cuenta.
    public const MESES_TRAS_LA_BAJA = 6;

    private const NOMBRES = ['max_cars' => ['carro', 'carros'], 'max_motorcycles' => ['moto', 'motos'], 'max_pets' => ['mascota', 'mascotas']];

    public function __construct(private readonly InvitacionesDeVisita $visitas, private readonly ModulosDelConjunto $modulos) {}

    public static function placa(?string $texto): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));
    }

    /** @return array<string, mixed>|null */
    public function delVecino(MiResidencia $r): ?array
    {
        $c = $this->vigente(ComplexCensus::where('complex_unit_id', $r->unidadId))->with(['vehiculos', 'mascotas'])->first();

        return $c === null ? null : self::ficha($c, $this->topes($r->complexId));
    }

    /** @param  array<string, mixed>  $datos */
    public function guarda(MiResidencia $r, int $quien, array $datos): ComplexCensus
    {
        $vehiculos = collect($datos['vehicles'] ?? [])->map(fn (array $v) => ['plate' => self::placa($v['plate'])] + $v)->unique('plate');

        return DB::transaction(function () use ($r, $quien, $datos, $vehiculos) {
            // El candado de la unidad: dos personas de la misma casa guardando a la vez no se pisan.
            DB::table('complex_units')->where('id', $r->unidadId)->lockForUpdate()->first();
            $this->desactivarVencidos($r->complexId);

            $censo = ComplexCensus::updateOrCreate(['complex_unit_id' => $r->unidadId, 'ended_at' => null], [
                'complex_id' => $r->complexId, 'tenure' => $datos['tenure'], 'status' => ComplexCensus::POR_REVISAR,
                'submitted_by' => $quien, 'submitted_at' => now(), 'review_note' => null,
            ]);

            // Pasar a arrendatario y volver a propietario pide otra revisión: de ahí depende ver la cartera.
            if ($censo->tenure !== ComplexCensus::PROPIETARIO) {
                $censo->update(['owner_verified_at' => null]);
            }

            $ajena = ComplexVehicle::where('complex_id', $r->complexId)->whereNull('ended_at')->whereIn('plate', $vehiculos->pluck('plate'))
                ->where('census_id', '<>', $censo->id)->value('plate');
            if ($ajena !== null) {
                throw new DomainException("La placa {$ajena} ya está en otro apartamento. Habla con la administración.");
            }

            $this->queQuepan($r->complexId, $vehiculos->countBy('type')->all(), count($datos['pets'] ?? []));
            $antes = $censo->vehiculos()->get()->keyBy('plate');
            $censo->vehiculos()->whereNotIn('plate', $vehiculos->pluck('plate'))->update(['ended_at' => now()]);
            foreach ($vehiculos as $v) {
                $igual = $antes[$v['plate']] ?? null;
                ComplexVehicle::updateOrCreate(['complex_id' => $r->complexId, 'plate' => $v['plate'], 'ended_at' => null], [
                    'census_id' => $censo->id, 'type' => $v['type'], 'description' => self::texto($v['description'] ?? null),
                    'reviewed_at' => $igual?->type === $v['type'] ? $igual->reviewed_at : null,
                ]);
            }

            $quedan = $censo->mascotas()->get();
            foreach ($datos['pets'] ?? [] as $m) {
                $m = ['type' => $m['type'], 'name' => trim($m['name']), 'breed' => self::texto($m['breed'] ?? null)];
                $igual = $quedan->search(fn (ComplexPet $p) => [$p->type, $p->name, $p->breed] === array_values($m));
                $igual === false ? ComplexPet::create(['census_id' => $censo->id] + $m) : $quedan->forget($igual);
            }
            ComplexPet::whereKey($quedan->modelKeys())->update(['ended_at' => now()]);

            $administradores = ComplexStaff::administradoresDe($r->complexId);
            if ($administradores !== []) {
                AvisarAlConjunto::dispatch($administradores, 'censo_por_revisar', "El apartamento {$r->apartamento} de la torre {$r->torre} actualizó sus datos.", [
                    'complex_id' => $r->complexId, 'census_id' => $censo->id,
                ])->afterCommit();
            }

            return $censo;
        });
    }

    // Sin nota queda revisado; con nota vuelve al vecino para que lo corrija.
    public function revisa(int $complexId, int $id, int $quien, ?string $nota): ?ComplexCensus
    {
        return DB::transaction(function () use ($complexId, $id, $quien, $nota) {
            $c = $this->vigente(ComplexCensus::where('complex_id', $complexId)->whereKey($id))->lockForUpdate()->first();
            if ($c === null) {
                return null;
            }
            $c->update([
                'status' => $nota === null ? ComplexCensus::REVISADO : ComplexCensus::POR_CORREGIR,
                'reviewed_by' => $quien, 'reviewed_at' => now(), 'review_note' => $nota,
                'owner_verified_at' => $nota === null && $c->tenure === ComplexCensus::PROPIETARIO ? now() : null,
            ]);
            $c->vehiculos()->when($nota === null, fn ($q) => $q->whereNull('reviewed_at'))->update(['reviewed_at' => $nota === null ? now() : null]);

            $vecinos = VecinosDelConjunto::deLaUnidad($complexId, $c->complex_unit_id);
            if ($vecinos !== []) {
                AvisarAlConjunto::dispatch($vecinos, $nota === null ? 'censo_revisado' : 'censo_por_corregir',
                    $nota ?? 'La administración revisó los datos de tu apartamento.', ['complex_id' => $complexId])->afterCommit();
            }

            return $c;
        });
    }

    // Residente con la placa ya revisada, o visita invitada para hoy que avisó su vehículo.
    /** @return array{kind: string, plate: string, type: string|null, description: string|null, tower: string|null, apartment: string|null, visitor: string|null, status: string|null}|null */
    public function deQuienEs(int $complexId, string $placa): ?array
    {
        $residente = $this->modulos->prendido($complexId, ModulosDelConjunto::CENSO) ? $this->delResidente($complexId, $placa) : null;

        return $residente ?? $this->deLaVisita($complexId, self::placa($placa));
    }

    /** @return array{max_cars: int, max_motorcycles: int, max_pets: int} */
    public function topes(int $complexId): array
    {
        $a = ComplexCensusSetting::findOr($complexId, fn () => new ComplexCensusSetting);

        return ['max_cars' => $a->max_cars, 'max_motorcycles' => $a->max_motorcycles, 'max_pets' => $a->max_pets];
    }

    // Al bajar un tope se le avisa a quien quedó pasado. Devuelve a cuántos apartamentos.
    /** @param  array<string, int>  $topes */
    public function guardarTopes(int $complexId, array $topes): int
    {
        return DB::transaction(function () use ($complexId, $topes) {
            $antes = $this->topes($complexId);
            ComplexCensusSetting::updateOrCreate(['complex_id' => $complexId], $topes);
            $ahora = $this->topes($complexId);
            $bajaron = array_filter($ahora, fn (int $n, string $cual) => $n < $antes[$cual], ARRAY_FILTER_USE_BOTH);
            if ($bajaron === []) {
                return 0;
            }

            $pasados = $this->pasados($this->conUnidad($complexId), $bajaron + ['max_cars' => self::TOPE, 'max_motorcycles' => self::TOPE, 'max_pets' => self::TOPE])->pluck('c.id');
            $censos = ComplexCensus::with(['vehiculos', 'mascotas'])->findMany($pasados);
            foreach ($censos as $c) {
                $vecinos = VecinosDelConjunto::deLaUnidad($complexId, $c->complex_unit_id);
                if ($vecinos !== []) {
                    AvisarAlConjunto::dispatch($vecinos, 'censo_sobra', 'Debes quitar '.self::enPalabras(self::sobran($c, $ahora)).' de los datos de tu apartamento.',
                        ['complex_id' => $complexId])->afterCommit();
                }
            }

            return $censos->count();
        });
    }

    // Solo placas revisadas: anotar una ajena no debe servir para que la dejen pasar.
    /** @return array{kind: string, plate: string, type: string|null, description: string|null, tower: string|null, apartment: string|null, visitor: string|null, status: string|null}|null */
    private function delResidente(int $complexId, string $placa): ?array
    {
        $v = $this->conUnidad($complexId)->join('complex_vehicles as v', 'v.census_id', '=', 'c.id')
            ->where('v.plate', self::placa($placa))->whereNull('v.ended_at')->whereNotNull('v.reviewed_at')
            ->first(['v.plate', 'v.type', 'v.description', 't.code as tower', 'u.unit_code']);

        return $v === null ? null : [
            'kind' => 'residente', 'plate' => $v->plate, 'type' => $v->type, 'description' => $v->description,
            'tower' => $v->tower, 'apartment' => $v->unit_code, 'visitor' => null, 'status' => null,
        ];
    }

    /** @return array{kind: string, plate: string, type: string|null, description: string|null, tower: string|null, apartment: string|null, visitor: string|null, status: string|null}|null */
    private function deLaVisita(int $complexId, string $placa): ?array
    {
        $hoy = $this->visitas->conVehiculoHoy($complexId)->filter(fn (RegistroDeVisita $r) => self::placa($r->plate) === $placa);
        $entradas = InvitacionesDeVisita::entradasDe($hoy->pluck('id'));
        foreach ($hoy as $r) {
            $i = $r->invitacion;
            if ($i !== null && $this->visitas->sigueSiendoResidente($i)) {
                return [
                    'kind' => 'visitante', 'plate' => $placa, 'type' => $r->vehicle, 'description' => null,
                    'tower' => $i->unit?->tower?->code, 'apartment' => $i->unit?->unit_code, 'visitor' => $r->name,
                    'status' => InvitacionesDeVisita::estadoDe($entradas->get($r->id), $i),
                ];
            }
        }

        return null;
    }

    // Si el conjunto bajó el tope, lo que ya estaba sigue valiendo hasta que el vecino guarde.
    /** @param  array<string, int>  $vehiculos */
    private function queQuepan(int $complexId, array $vehiculos, int $mascotas): void
    {
        $hay = ['max_cars' => $vehiculos['carro'] ?? 0, 'max_motorcycles' => $vehiculos['moto'] ?? 0, 'max_pets' => $mascotas];
        foreach ($this->topes($complexId) as $cual => $tope) {
            if ($hay[$cual] > $tope) {
                [$uno, $varios] = self::NOMBRES[$cual];
                throw new DomainException($tope === 0 ? "Tu conjunto no permite {$varios}."
                    : "Tu conjunto permite máximo {$tope} ".($tope === 1 ? $uno : $varios).' por apartamento.');
            }
        }
    }

    /**
     * @param  array<string, int>  $topes
     * @return array{max_cars: int, max_motorcycles: int, max_pets: int}
     */
    private static function sobran(ComplexCensus $c, array $topes): array
    {
        return [
            'max_cars' => max(0, $c->vehiculos->where('type', 'carro')->count() - $topes['max_cars']),
            'max_motorcycles' => max(0, $c->vehiculos->where('type', 'moto')->count() - $topes['max_motorcycles']),
            'max_pets' => max(0, $c->mascotas->count() - $topes['max_pets']),
        ];
    }

    /** @param  array<string, int>  $sobran */
    private static function enPalabras(array $sobran): string
    {
        return collect($sobran)->filter()->map(fn (int $n, string $cual) => $n.' '.self::NOMBRES[$cual][$n === 1 ? 0 : 1])->join(', ', ' y ');
    }

    /** @param  array<string, int>  $topes */
    private function pasados(Builder $q, array $topes): Builder
    {
        $vehiculos = '(select count(*) from complex_vehicles v where v.census_id = c.id and v.ended_at is null and v.type = ?) > ?';

        return $q->where(fn ($o) => $o->whereRaw($vehiculos, ['carro', $topes['max_cars']])->orWhereRaw($vehiculos, ['moto', $topes['max_motorcycles']])
            ->orWhereRaw('(select count(*) from complex_pets p where p.census_id = c.id and p.ended_at is null) > ?', [$topes['max_pets']]));
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function lista(int $complexId, array $filtros): array
    {
        $placa = self::placa($filtros['placa'] ?? null);
        $topes = $this->topes($complexId);
        $pagina = $this->conUnidad($complexId)
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('c.status', $v))
            ->when($filtros['pasados'] ?? null, fn ($q) => $this->pasados($q, $topes))
            ->when($filtros['tenencia'] ?? null, fn ($q, $v) => $q->where('c.tenure', $v))
            ->when($filtros['torre'] ?? null, fn ($q, $v) => $q->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $v)))
            ->when($filtros['apartamento'] ?? null, fn ($q, $v) => $q->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $v)))
            ->when($placa !== '', fn ($q) => $q->whereExists(fn ($v) => $v->from('complex_vehicles as v')
                ->whereColumn('v.census_id', 'c.id')->whereNull('v.ended_at')->where('v.plate', 'like', "%{$placa}%")))
            // Primero lo que espera por la administración.
            ->orderByRaw('c.status = ? desc', [ComplexCensus::POR_REVISAR])
            ->orderByRaw('LENGTH(t.code), t.code, LENGTH(u.unit_code), u.unit_code')
            ->paginate((int) ($filtros['por_pagina'] ?? 20), ['c.id', 't.code as tower', 'u.unit_code'], 'pagina', (int) ($filtros['pagina'] ?? 1));

        $censos = ComplexCensus::with(['vehiculos', 'mascotas'])->findMany(collect($pagina->items())->pluck('id'))->keyBy('id');

        return [
            'data' => array_values(array_map(
                fn ($f) => ['id' => (int) $f->id, 'tower' => $f->tower, 'apartment' => $f->unit_code] + self::ficha($censos[$f->id], $topes), $pagina->items(),
            )),
            'meta' => ['page' => $pagina->currentPage(), 'per_page' => $pagina->perPage(), 'total' => $pagina->total(), 'last_page' => $pagina->lastPage()],
        ];
    }

    /** @return array<string, int|null> */
    public function totales(int $complexId): array
    {
        $c = $this->conUnidad($complexId)->selectRaw('count(*) as censados')
            ->selectRaw('count(*) filter (where c.status = ?) as por_revisar', [ComplexCensus::POR_REVISAR])
            ->selectRaw('count(*) filter (where c.tenure = ?) as propietarios', [ComplexCensus::PROPIETARIO])
            ->selectRaw('count(*) filter (where c.tenure = ?) as arrendatarios', [ComplexCensus::ARRENDATARIO])->first();
        $v = $this->conUnidad($complexId)->join('complex_vehicles as v', 'v.census_id', '=', 'c.id')->whereNull('v.ended_at')->groupBy('v.type')
            ->selectRaw('v.type, count(*) as n')->pluck('n', 'type');
        $forma = DB::table('residential_complexes')->where('id', $complexId)->first(['towers_count', 'apartments_per_tower']);

        return [
            'apartamentos' => (int) (($forma->towers_count ?? 0) * ($forma->apartments_per_tower ?? 0)) ?: null,
            'censados' => (int) ($c->censados ?? 0), 'por_revisar' => (int) ($c->por_revisar ?? 0),
            'pasados' => $this->pasados($this->conUnidad($complexId), $this->topes($complexId))->count(),
            'propietarios' => (int) ($c->propietarios ?? 0), 'arrendatarios' => (int) ($c->arrendatarios ?? 0),
            'carros' => (int) ($v['carro'] ?? 0), 'motos' => (int) ($v['moto'] ?? 0),
            'mascotas' => (int) $this->conUnidad($complexId)->join('complex_pets as p', 'p.census_id', '=', 'c.id')->whereNull('p.ended_at')->count(),
        ];
    }

    // Lo llama el comando diario: nadie de los que lo llenaron vive ya ahí.
    public function desactivarLosDeQuienesSeFueron(): int
    {
        return $this->desactivarVencidos(null);
    }

    // La placa deja de valer al cerrar la cuenta; el registro se borra a los seis meses.
    public function borrarLosDeCuentasCerradas(): int
    {
        return DB::table('complex_censuses')->whereIn('submitted_by', DB::table('users')->select('id')
            ->whereNotNull('deleted_at')->where('deleted_at', '<', now()->subMonths(self::MESES_TRAS_LA_BAJA)))->delete();
    }

    /** @param  Collection<int, mixed>  $ids */
    public static function desactivar(Collection $ids): int
    {
        foreach (['complex_vehicles', 'complex_pets'] as $tabla) {
            DB::table($tabla)->whereIn('census_id', $ids)->whereNull('ended_at')->update(['ended_at' => now()]);
        }

        return DB::table('complex_censuses')->whereIn('id', $ids)->whereNull('ended_at')->update(['ended_at' => now()]);
    }

    /**
     * @param  array<string, int>  $topes
     * @return array<string, mixed>
     */
    private static function ficha(ComplexCensus $c, array $topes): array
    {
        return [
            'tenure' => $c->tenure, 'status' => $c->status, 'review_note' => $c->review_note,
            'submitted_at' => $c->submitted_at->toIso8601String(), 'reviewed_at' => $c->reviewed_at?->toIso8601String(),
            'vehicles' => $c->vehiculos->map(fn (ComplexVehicle $v) => [
                'type' => $v->type, 'plate' => $v->plate, 'description' => $v->description, 'reviewed' => $v->reviewed_at !== null,
            ])->values()->all(),
            'sobran' => self::sobran($c, $topes),
            'pets' => $c->mascotas->map(fn (ComplexPet $m) => ['type' => $m->type, 'name' => $m->name, 'breed' => $m->breed])->values()->all(),
        ];
    }

    private function conUnidad(int $complexId): Builder
    {
        return $this->vigente(DB::table('complex_censuses as c')
            ->join('complex_units as u', 'u.id', '=', 'c.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('c.complex_id', $complexId), 'c');
    }

    private function desactivarVencidos(?int $complexId): int
    {
        return DB::transaction(function () use ($complexId) {
            $vencidos = DB::table('complex_censuses')->whereNull('ended_at')->when($complexId, fn ($q) => $q->where('complex_id', $complexId))
                ->whereNotIn('id', $this->vigente(DB::table('complex_censuses'))->select('id'))->pluck('id');

            return self::desactivar($vencidos);
        });
    }

    // Vale mientras siga ahí alguien confirmado que ya vivía cuando se llenó.
    /**
     * @template T
     *
     * @param  T  $q
     * @return T
     */
    private function vigente(mixed $q, string $tabla = 'complex_censuses'): mixed
    {
        return $q->whereNull("{$tabla}.ended_at")->whereExists(fn ($m) => $m->from('complex_unit_memberships as m')->whereColumn('m.complex_unit_id', "{$tabla}.complex_unit_id")
            ->whereNull('m.ended_at')->where('m.confirmation_status', 'confirmed')->whereColumn('m.started_at', '<=', "{$tabla}.submitted_at"));
    }

    private static function texto(?string $t): ?string
    {
        return trim((string) $t) ?: null;
    }
}
