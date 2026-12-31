<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexCensus;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Solo a residentes confirmados: decir «vivo en el 502» no basta para recibir lo del edificio.
final class VecinosDelConjunto
{
    /** @return list<int> */
    public static function de(int $complexId, ?string $torre = null): array
    {
        return self::consulta($complexId)->when($torre !== null, fn ($q) => $q->where('tower_code', $torre))
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    // Lo dice el censo del apartamento: quien no lo ha llenado solo recibe lo que va para todos.
    /** @return list<int> */
    public static function deLaAudiencia(int $complexId, string $audiencia, ?string $torre = null): array
    {
        if ($audiencia === CarteleraDelConjunto::TODOS) {
            return self::de($complexId, $torre);
        }

        return self::consulta($complexId)->when($torre !== null, fn ($q) => $q->where('tower_code', $torre))
            ->whereIn('complex_unit_id', DB::table('complex_censuses')->whereNull('ended_at')
                ->where('tenure', $audiencia === CarteleraDelConjunto::PROPIETARIOS ? ComplexCensus::PROPIETARIO : ComplexCensus::ARRENDATARIO)
                ->select('complex_unit_id'))
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    public static function audienciaDe(int $unidadId): string
    {
        return match (DB::table('complex_censuses')->where('complex_unit_id', $unidadId)->whereNull('ended_at')->value('tenure')) {
            ComplexCensus::PROPIETARIO => CarteleraDelConjunto::PROPIETARIOS,
            ComplexCensus::ARRENDATARIO => CarteleraDelConjunto::ARRENDATARIOS,
            default => CarteleraDelConjunto::TODOS,
        };
    }

    // Con `$desde`, solo quien ya vivía ahí: lo anterior era de otra familia.
    /** @return list<int> */
    public static function deLaUnidad(int $complexId, int $unidadId, ?DateTimeInterface $desde = null): array
    {
        return self::consulta($complexId)->where('complex_unit_id', $unidadId)
            ->when($desde !== null, fn ($q) => $q->where('started_at', '<', CarbonImmutable::instance($desde)->addSecond()))
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private static function consulta(int $complexId): Builder
    {
        return DB::table('v_complex_active_residents')->where('complex_id', $complexId)
            ->where('confirmation_status', 'confirmed');
    }
}
