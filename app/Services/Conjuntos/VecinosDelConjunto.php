<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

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

    /** @return list<int> */
    public static function deLaUnidad(int $complexId, int $unidadId): array
    {
        return self::consulta($complexId)->where('complex_unit_id', $unidadId)
            ->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all();
    }

    private static function consulta(int $complexId): Builder
    {
        return DB::table('v_complex_active_residents')->where('complex_id', $complexId)
            ->where('confirmation_status', 'confirmed');
    }
}
