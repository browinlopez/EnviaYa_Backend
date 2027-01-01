<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Varias cifras sueltas en una sola ida a la base.
 *
 * El inicio del panel hacía unos cuarenta `count()` de una fila cada uno: la
 * base contesta cada uno en nada y lo que se paga es el viaje de ida y vuelta.
 * Aquí cada cifra sigue siendo su propia subconsulta —mismo filtro, mismo
 * resultado— pero viajan juntas en un `SELECT (…) AS a, (…) AS b`.
 */
final class CifrasDeUnaVez
{
    /**
     * @param  array<string, Builder|EloquentBuilder>  $cifras  cada una ya con su agregado en el select
     * @return array<string, int|float|null>
     */
    public static function de(array $cifras): array
    {
        $q = DB::query();

        foreach ($cifras as $clave => $sub) {
            $q->selectSub($sub, $clave);
        }

        return (array) $q->first();
    }

    /** Lo mismo que `->count()`, como subconsulta. */
    public static function contar(Builder|EloquentBuilder $q): Builder
    {
        return self::base($q)->selectRaw('COUNT(*)');
    }

    /** `->sum($columna)` como subconsulta; sin filas da null y quien la lee la pasa a número. */
    public static function sumar(Builder|EloquentBuilder $q, string $columna): Builder
    {
        $base = self::base($q);

        return $base->selectRaw('SUM('.$base->getGrammar()->wrap($columna).')');
    }

    /** `->pluck(...)->count()` de una consulta agrupada: cuántos grupos salen. */
    public static function contarGrupos(Builder $agrupada): Builder
    {
        return DB::query()->fromSub($agrupada, 'g')->selectRaw('COUNT(*)');
    }

    private static function base(Builder|EloquentBuilder $q): Builder
    {
        return $q instanceof EloquentBuilder ? $q->toBase() : $q;
    }
}
