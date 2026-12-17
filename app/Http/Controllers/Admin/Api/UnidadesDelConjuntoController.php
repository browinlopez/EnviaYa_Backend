<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AgregarUnidadesRequest;
use App\Http\Requests\Admin\TorreDelConjuntoRequest;
use App\Http\Requests\Admin\UnidadDelConjuntoRequest;
use App\Services\Conjuntos\UnidadDelConjunto;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Torres y apartamentos de un conjunto desde el panel: antes solo se corregían a mano en la base.
class UnidadesDelConjuntoController extends Controller
{
    /** Torres con sus apartamentos y residentes de cada uno, confirmados y por confirmar. */
    public function index(int $id): JsonResponse
    {
        $conjunto = DB::table('residential_complexes')->where('id', $id)
            ->first(['id', 'name', 'towers_count', 'apartments_per_tower']);
        abort_if($conjunto === null, 404, 'El conjunto no existe.');

        $residentes = DB::table('v_complex_active_residents')
            ->where('complex_id', $id)
            ->groupBy('complex_unit_id')
            ->selectRaw('complex_unit_id')
            ->selectRaw("count(*) filter (where confirmation_status = 'confirmed') as confirmados")
            ->selectRaw("count(*) filter (where confirmation_status <> 'confirmed') as pendientes")
            ->get()->keyBy('complex_unit_id');

        $unidades = DB::table('complex_units')->where('complex_id', $id)
            ->get(['id', 'tower_id', 'unit_code', 'is_active'])
            ->map(fn ($u) => [
                'id' => (int) $u->id,
                'tower_id' => (int) $u->tower_id,
                'unit_code' => $u->unit_code,
                'is_active' => (bool) $u->is_active,
                'residentes' => (int) ($residentes[$u->id]->confirmados ?? 0),
                'pendientes' => (int) ($residentes[$u->id]->pendientes ?? 0),
            ])
            ->sortBy('unit_code', SORT_NATURAL)
            ->groupBy('tower_id');

        $torres = DB::table('complex_towers')->where('complex_id', $id)
            ->get(['id', 'code', 'name', 'is_active'])
            ->sortBy('code', SORT_NATURAL)
            ->map(fn ($t) => [
                'id' => (int) $t->id,
                'code' => $t->code,
                'name' => $t->name,
                'is_active' => (bool) $t->is_active,
                'units' => ($unidades[$t->id] ?? collect())->values(),
            ])
            ->values();

        return response()->json([
            'complex' => [
                'id' => (int) $conjunto->id,
                'name' => $conjunto->name,
                'towers_count' => $conjunto->towers_count !== null ? (int) $conjunto->towers_count : null,
                'apartments_per_tower' => $conjunto->apartments_per_tower !== null ? (int) $conjunto->apartments_per_tower : null,
            ],
            'towers' => $torres,
        ]);
    }

    public function storeTower(TorreDelConjuntoRequest $request, int $id): JsonResponse
    {
        abort_if(! DB::table('residential_complexes')->where('id', $id)->exists(), 404, 'El conjunto no existe.');

        $datos = $request->validated();
        $codigo = UnidadDelConjunto::codigoDeTorre($datos['code']);
        if ($codigo === null) {
            return $this->invalido('code', 'El código de la torre no puede quedar vacío.');
        }
        if (DB::table('complex_towers')->where('complex_id', $id)->where('code', $codigo)->exists()) {
            return $this->invalido('code', "Ya existe la torre {$codigo} en este conjunto.");
        }

        $torreId = DB::table('complex_towers')->insertGetId([
            'complex_id' => $id,
            'code' => $codigo,
            'name' => trim((string) ($datos['name'] ?? '')) ?: null,
            'is_active' => $datos['is_active'] ?? true,
        ]);

        return response()->json(['message' => "Torre {$codigo} creada.", 'tower_id' => $torreId], 201);
    }

    public function updateTower(TorreDelConjuntoRequest $request, int $tower): JsonResponse
    {
        $torre = DB::table('complex_towers')->where('id', $tower)->first();
        abort_if($torre === null, 404, 'La torre no existe.');

        $datos = $request->validated();
        $cambios = [];

        if (array_key_exists('code', $datos)) {
            $codigo = UnidadDelConjunto::codigoDeTorre($datos['code']);
            if ($codigo === null) {
                return $this->invalido('code', 'El código de la torre no puede quedar vacío.');
            }
            $choca = DB::table('complex_towers')->where('complex_id', $torre->complex_id)
                ->where('code', $codigo)->where('id', '<>', $tower)->exists();
            if ($choca) {
                return $this->invalido('code', "Ya existe la torre {$codigo} en este conjunto.");
            }
            $cambios['code'] = $codigo;
        }
        if (array_key_exists('name', $datos)) {
            $cambios['name'] = trim((string) $datos['name']) ?: null;
        }
        if (array_key_exists('is_active', $datos)) {
            // Apagarla la saca de la app: con gente viviendo ahí dejaría direcciones huérfanas.
            if (! $datos['is_active'] && ($n = $this->residentesDe('t.id', $tower)) > 0) {
                return $this->invalido('is_active', "No se puede desactivar: {$n} residente(s) viven en esta torre.");
            }
            $cambios['is_active'] = (bool) $datos['is_active'];
        }

        if ($cambios) {
            DB::table('complex_towers')->where('id', $tower)->update($cambios);
        }

        return response()->json(['message' => 'Torre actualizada.']);
    }

    public function storeUnits(AgregarUnidadesRequest $request, int $tower): JsonResponse
    {
        $torre = DB::table('complex_towers')->where('id', $tower)->first(['id', 'complex_id', 'code']);
        abort_if($torre === null, 404, 'La torre no existe.');

        $codigos = collect($request->validated()['codes'])
            ->map(fn ($c) => UnidadDelConjunto::codigoDeApartamento((string) $c))
            ->filter()->unique()->values();

        if ($codigos->isEmpty()) {
            return $this->invalido('codes', 'Escribe al menos un apartamento.');
        }

        $existentes = DB::table('complex_units')->where('tower_id', $tower)
            ->whereIn('unit_code', $codigos)->pluck('unit_code');
        $nuevos = $codigos->diff($existentes)->values();

        DB::table('complex_units')->insertOrIgnore($nuevos->map(fn ($c) => [
            'complex_id' => $torre->complex_id, 'tower_id' => $tower, 'unit_code' => $c,
        ])->all());

        return response()->json([
            'message' => "{$nuevos->count()} apartamento(s) agregados a la torre {$torre->code}.",
            'creados' => $nuevos->count(),
            'ya_existian' => $existentes->values(),
        ], 201);
    }

    public function updateUnit(UnidadDelConjuntoRequest $request, int $unit): JsonResponse
    {
        $unidad = DB::table('complex_units')->where('id', $unit)->first();
        abort_if($unidad === null, 404, 'El apartamento no existe.');

        $datos = $request->validated();
        $cambios = [];

        if (array_key_exists('unit_code', $datos)) {
            $codigo = UnidadDelConjunto::codigoDeApartamento($datos['unit_code']);
            if ($codigo === null) {
                return $this->invalido('unit_code', 'El código del apartamento no puede quedar vacío.');
            }
            $choca = DB::table('complex_units')->where('tower_id', $unidad->tower_id)
                ->where('unit_code', $codigo)->where('id', '<>', $unit)->exists();
            if ($choca) {
                return $this->invalido('unit_code', "Ya existe el apartamento {$codigo} en esa torre.");
            }
            $cambios['unit_code'] = $codigo;
        }
        if (array_key_exists('is_active', $datos)) {
            if (! $datos['is_active'] && ($n = $this->residentesDe('u.id', $unit)) > 0) {
                return $this->invalido('is_active', "No se puede desactivar: {$n} residente(s) viven en este apartamento.");
            }
            $cambios['is_active'] = (bool) $datos['is_active'];
        }

        if ($cambios) {
            DB::table('complex_units')->where('id', $unit)->update($cambios);
        }

        return response()->json(['message' => 'Apartamento actualizado.']);
    }

    private function residentesDe(string $columna, int $id): int
    {
        return DB::table('complex_unit_memberships as m')
            ->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->join('complex_towers as t', 't.id', '=', 'u.tower_id')
            ->whereNull('m.ended_at')
            ->where($columna, $id)
            ->distinct()->count('m.user_id');
    }

    private function invalido(string $campo, string $mensaje): JsonResponse
    {
        return response()->json(['message' => $mensaje, 'errors' => [$campo => [$mensaje]]], 422);
    }
}
