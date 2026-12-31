<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\Conjunto\ComplexCensus;
use App\Models\Conjunto\ComplexUnitMembership;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Dueño es quien vive ahí y la administración ya se lo revisó en el censo. Decirlo no basta.
final class PropietariosDelConjunto
{
    // `m` es la residencia. Quien llegó después de la revisión pudo ser el nuevo arrendatario.
    public static function soloDuenos(Builder $q): Builder
    {
        return $q->whereExists(fn ($c) => $c->from('complex_censuses as c')
            ->whereColumn('c.complex_unit_id', 'm.complex_unit_id')->whereNull('c.ended_at')->where('c.tenure', ComplexCensus::PROPIETARIO)
            ->whereColumn('c.owner_verified_at', '>=', 'm.started_at'));
    }

    /** @return list<int> */
    public static function de(int $complexId): array
    {
        return self::ids(self::consulta($complexId));
    }

    /** @return list<int> */
    public static function deLaUnidad(int $complexId, int $unidadId): array
    {
        return self::ids(self::consulta($complexId)->where('m.complex_unit_id', $unidadId));
    }

    public static function esDueno(int $complexId, int $unidadId, int $quien): bool
    {
        return self::consulta($complexId)->where('m.complex_unit_id', $unidadId)->where('m.user_id', $quien)->exists();
    }

    private static function consulta(int $complexId): Builder
    {
        return self::soloDuenos(DB::table('complex_unit_memberships as m')->join('complex_units as u', 'u.id', '=', 'm.complex_unit_id')
            ->where('u.complex_id', $complexId)->whereNull('m.ended_at')->where('m.confirmation_status', ComplexUnitMembership::CONFIRMADA));
    }

    /** @return list<int> */
    private static function ids(Builder $q): array
    {
        return array_values($q->distinct()->pluck('m.user_id')->map(fn ($id) => (int) $id)->all());
    }
}
