<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Buyer\ResidentialComplex;
use App\Models\Conjunto\ComplexTower;
use App\Models\Conjunto\ComplexUnit;
use Illuminate\Http\JsonResponse;

// Lo que la app ofrece al guardar la dirección en un conjunto: solo códigos, nada de quién vive.
class CatalogoDelConjunto
{
    private const TOPE_TORRES = 200;

    private const TOPE_UNIDADES = 5000;

    /**
     * @return array{complex_id: int, towers_count: int|null, apartments_per_tower: int|null, towers: list<array{code: string, name: string, units: list<string>}>}|null
     */
    public function de(int $complexId): ?array
    {
        $conjunto = ResidentialComplex::query()->where('status', 1)->find($complexId);

        if ($conjunto === null) {
            return null;
        }

        $torres = ComplexTower::query()
            ->where('complex_id', $complexId)
            ->where('is_active', true)
            ->limit(self::TOPE_TORRES)
            ->get(['id', 'code', 'name']);

        $porTorre = [];
        $nombres = [];
        foreach ($torres as $t) {
            $porTorre[(string) $t->code] = [];
            $nombres[(string) $t->code] = trim((string) $t->name) !== '' ? trim((string) $t->name) : (string) $t->code;
        }
        $codigoDe = $torres->pluck('code', 'id');

        ComplexUnit::query()
            ->where('complex_id', $complexId)
            ->where('is_active', true)
            ->whereIn('tower_id', $codigoDe->keys())
            ->limit(self::TOPE_UNIDADES)
            ->get(['tower_id', 'unit_code'])
            ->each(function (ComplexUnit $u) use (&$porTorre, $codigoDe) {
                $porTorre[(string) $codigoDe[$u->tower_id]][(string) $u->unit_code] = true;
            });

        return [
            'complex_id' => $complexId,
            'towers_count' => $conjunto->towers_count !== null ? (int) $conjunto->towers_count : null,
            'apartments_per_tower' => $conjunto->apartments_per_tower !== null ? (int) $conjunto->apartments_per_tower : null,
            'towers' => $this->armar($porTorre, $nombres, $conjunto->towers_count !== null ? (int) $conjunto->towers_count : null),
        ];
    }

    // La torre ya tiene todos los apartamentos que el conjunto declaró: uno más sería inventado.
    public function admite(int $complexId, ?string $torre, ?string $apartamento): bool
    {
        $codigoTorre = UnidadDelConjunto::codigoDeTorre($torre);
        $codigoApto = UnidadDelConjunto::codigoDeApartamento($apartamento);
        $porTorre = ResidentialComplex::query()->whereKey($complexId)->value('apartments_per_tower');

        if ($codigoTorre === null || $codigoApto === null || $porTorre === null) {
            return true;
        }

        $torreId = ComplexTower::query()->where('complex_id', $complexId)->where('code', $codigoTorre)->value('id');

        if ($torreId === null) {
            return true;
        }

        $unidades = ComplexUnit::query()->where('tower_id', $torreId)->where('is_active', true);

        return (clone $unidades)->where('unit_code', $codigoApto)->exists()
            || $unidades->count() < (int) $porTorre;
    }

    // El conjunto declaró cinco torres: la 99 es un error de dedo.
    public function torreInventada(int $complexId, ?string $torre): bool
    {
        $codigo = UnidadDelConjunto::codigoDeTorre($torre);
        $declaradas = (int) ResidentialComplex::query()->whereKey($complexId)->value('towers_count');
        $torres = ComplexTower::query()->where('complex_id', $complexId);

        if ($codigo === null || $declaradas === 0 || (clone $torres)->where('code', $codigo)->exists()) {
            return false;
        }

        return $torres->count() >= $declaradas || (ctype_digit($codigo) && (int) $codigo > $declaradas);
    }

    // El apartamento que no está en una torre ya completa: así nació «Torre 2 · Apto 3» del registro.
    public static function apartamentoInventado(ResidentialComplex $c, ?string $torre): JsonResponse
    {
        return response()->json([
            'message' => "Ese apartamento no está en la torre {$torre} de {$c->name}: elígelo de la lista.",
            'errors' => ['apartment' => ['Ese apartamento no existe en esa torre.']],
            'reason' => 'apartamento_inexistente',
        ], 422);
    }

    /**
     * @param  array<string, array<string, true>>  $porTorre
     * @param  array<string, string>  $nombres
     * @return list<array{code: string, name: string, units: list<string>}>
     */
    private function armar(array $porTorre, array $nombres, ?int $torresDeclaradas): array
    {
        // Si las torres reales son números, las declaradas por el administrador completan las que faltan.
        $soloNumeros = array_filter(array_keys($porTorre), fn ($c) => ! ctype_digit((string) $c)) === [];

        if ($soloNumeros && $torresDeclaradas !== null && $torresDeclaradas > 0) {
            foreach (range(1, min($torresDeclaradas, self::TOPE_TORRES)) as $n) {
                $porTorre[(string) $n] ??= [];
            }
        }

        $codigos = array_map('strval', array_keys($porTorre));
        natcasesort($codigos);

        return array_values(array_map(function (string $codigo) use ($porTorre, $nombres) {
            $unidades = array_map('strval', array_keys($porTorre[$codigo]));
            natcasesort($unidades);

            return ['code' => $codigo, 'name' => $nombres[$codigo] ?? $codigo, 'units' => array_values($unidades)];
        }, $codigos));
    }
}
