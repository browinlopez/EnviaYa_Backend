<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Jobs\AvisarAlConjunto;
use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexPet;
use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\ComplexVehicle;
use DomainException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// El vecino lo llena y la administración lo revisa. Al mudarse, lo suyo deja de valer.
final class CensoDelConjunto
{
    public const TOPE = 10;

    public static function placa(?string $texto): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $texto));
    }

    /** @return array<string, mixed>|null */
    public function delVecino(MiResidencia $r): ?array
    {
        $c = $this->vigente(ComplexCensus::where('complex_unit_id', $r->unidadId))->with(['vehiculos', 'mascotas'])->first();

        return $c === null ? null : self::ficha($c);
    }

    /** @param  array<string, mixed>  $datos */
    public function guarda(MiResidencia $r, int $quien, array $datos): ComplexCensus
    {
        $vehiculos = collect($datos['vehicles'] ?? [])->map(fn (array $v) => ['plate' => self::placa($v['plate'])] + $v)->unique('plate');

        return DB::transaction(function () use ($r, $quien, $datos, $vehiculos) {
            // El candado de la unidad: dos personas de la misma casa guardando a la vez no se pisan.
            DB::table('complex_units')->where('id', $r->unidadId)->lockForUpdate()->first();
            $this->borrarVencidos($r->complexId);

            $censo = ComplexCensus::updateOrCreate(['complex_unit_id' => $r->unidadId], [
                'complex_id' => $r->complexId, 'tenure' => $datos['tenure'], 'status' => ComplexCensus::POR_REVISAR,
                'submitted_by' => $quien, 'submitted_at' => now(), 'review_note' => null,
            ]);

            // Pasar a arrendatario y volver a propietario pide otra revisión: de ahí depende ver la cartera.
            if ($censo->tenure !== ComplexCensus::PROPIETARIO) {
                $censo->update(['owner_verified_at' => null]);
            }

            $ajena = ComplexVehicle::where('complex_id', $r->complexId)->whereIn('plate', $vehiculos->pluck('plate'))
                ->where('census_id', '<>', $censo->id)->value('plate');
            if ($ajena !== null) {
                throw new DomainException("La placa {$ajena} ya está en otro apartamento. Habla con la administración.");
            }

            $antes = $censo->vehiculos()->get()->keyBy('plate');
            $censo->vehiculos()->whereNotIn('plate', $vehiculos->pluck('plate'))->delete();
            foreach ($vehiculos as $v) {
                $igual = $antes[$v['plate']] ?? null;
                ComplexVehicle::updateOrCreate(['complex_id' => $r->complexId, 'plate' => $v['plate']], [
                    'census_id' => $censo->id, 'type' => $v['type'], 'description' => self::texto($v['description'] ?? null),
                    'reviewed_at' => $igual?->type === $v['type'] ? $igual->reviewed_at : null,
                ]);
            }

            $censo->mascotas()->delete();
            foreach ($datos['pets'] ?? [] as $m) {
                ComplexPet::create(['census_id' => $censo->id, 'type' => $m['type'], 'name' => trim($m['name']), 'breed' => self::texto($m['breed'] ?? null)]);
            }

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

    // Solo placas revisadas: anotar una ajena no debe servir para que la dejen pasar.
    /** @return array{plate: string, type: string, description: string|null, tower: string, apartment: string}|null */
    public function deQuienEs(int $complexId, string $placa): ?array
    {
        $v = $this->conUnidad($complexId)->join('complex_vehicles as v', 'v.census_id', '=', 'c.id')
            ->where('v.plate', self::placa($placa))->whereNotNull('v.reviewed_at')
            ->first(['v.plate', 'v.type', 'v.description', 't.code as tower', 'u.unit_code']);

        return $v === null ? null : [
            'plate' => $v->plate, 'type' => $v->type, 'description' => $v->description, 'tower' => $v->tower, 'apartment' => $v->unit_code,
        ];
    }

    /**
     * @param  array<string, mixed>  $filtros
     * @return array{data: list<array<string, mixed>>, meta: array<string, int>}
     */
    public function lista(int $complexId, array $filtros): array
    {
        $placa = self::placa($filtros['placa'] ?? null);
        $pagina = $this->conUnidad($complexId)
            ->when($filtros['estado'] ?? null, fn ($q, $v) => $q->where('c.status', $v))
            ->when($filtros['tenencia'] ?? null, fn ($q, $v) => $q->where('c.tenure', $v))
            ->when($filtros['torre'] ?? null, fn ($q, $v) => $q->where('t.code', UnidadDelConjunto::codigoDeTorre((string) $v)))
            ->when($filtros['apartamento'] ?? null, fn ($q, $v) => $q->where('u.unit_code', UnidadDelConjunto::codigoDeApartamento((string) $v)))
            ->when($placa !== '', fn ($q) => $q->whereExists(fn ($v) => $v->from('complex_vehicles as v')
                ->whereColumn('v.census_id', 'c.id')->where('v.plate', 'like', "%{$placa}%")))
            // Primero lo que espera por la administración.
            ->orderByRaw('c.status = ? desc', [ComplexCensus::POR_REVISAR])
            ->orderByRaw('LENGTH(t.code), t.code, LENGTH(u.unit_code), u.unit_code')
            ->paginate((int) ($filtros['por_pagina'] ?? 20), ['c.id', 't.code as tower', 'u.unit_code'], 'pagina', (int) ($filtros['pagina'] ?? 1));

        $censos = ComplexCensus::with(['vehiculos', 'mascotas'])->findMany(collect($pagina->items())->pluck('id'))->keyBy('id');

        return [
            'data' => array_values(array_map(
                fn ($f) => ['id' => (int) $f->id, 'tower' => $f->tower, 'apartment' => $f->unit_code] + self::ficha($censos[$f->id]), $pagina->items(),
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
        $v = $this->conUnidad($complexId)->join('complex_vehicles as v', 'v.census_id', '=', 'c.id')->groupBy('v.type')
            ->selectRaw('v.type, count(*) as n')->pluck('n', 'type');
        $forma = DB::table('residential_complexes')->where('id', $complexId)->first(['towers_count', 'apartments_per_tower']);

        return [
            'apartamentos' => (int) (($forma->towers_count ?? 0) * ($forma->apartments_per_tower ?? 0)) ?: null,
            'censados' => (int) ($c->censados ?? 0), 'por_revisar' => (int) ($c->por_revisar ?? 0),
            'propietarios' => (int) ($c->propietarios ?? 0), 'arrendatarios' => (int) ($c->arrendatarios ?? 0),
            'carros' => (int) ($v['carro'] ?? 0), 'motos' => (int) ($v['moto'] ?? 0),
            'mascotas' => (int) $this->conUnidad($complexId)->join('complex_pets as p', 'p.census_id', '=', 'c.id')->count(),
        ];
    }

    // Lo llama el comando diario: nadie de los que lo llenaron vive ya ahí.
    public function podar(): int
    {
        return $this->borrarVencidos(null);
    }

    /** @return array<string, mixed> */
    private static function ficha(ComplexCensus $c): array
    {
        return [
            'tenure' => $c->tenure, 'status' => $c->status, 'review_note' => $c->review_note,
            'submitted_at' => $c->submitted_at->toIso8601String(), 'reviewed_at' => $c->reviewed_at?->toIso8601String(),
            'vehicles' => $c->vehiculos->map(fn (ComplexVehicle $v) => [
                'type' => $v->type, 'plate' => $v->plate, 'description' => $v->description, 'reviewed' => $v->reviewed_at !== null,
            ])->values()->all(),
            'pets' => $c->mascotas->map(fn (ComplexPet $m) => ['type' => $m->type, 'name' => $m->name, 'breed' => $m->breed])->values()->all(),
        ];
    }

    private function conUnidad(int $complexId): Builder
    {
        return $this->vigente(DB::table('complex_censuses as c')
            ->join('complex_units as u', 'u.id', '=', 'c.complex_unit_id')->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->where('c.complex_id', $complexId), 'c');
    }

    private function borrarVencidos(?int $complexId): int
    {
        $vigentes = $this->vigente(DB::table('complex_censuses'))->select('id');

        return DB::table('complex_censuses')->when($complexId, fn ($q) => $q->where('complex_id', $complexId))->whereNotIn('id', $vigentes)->delete();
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
        return $q->whereExists(fn ($m) => $m->from('complex_unit_memberships as m')->whereColumn('m.complex_unit_id', "{$tabla}.complex_unit_id")
            ->whereNull('m.ended_at')->where('m.confirmation_status', 'confirmed')->whereColumn('m.started_at', '<=', "{$tabla}.submitted_at"));
    }

    private static function texto(?string $t): ?string
    {
        return trim((string) $t) ?: null;
    }
}
