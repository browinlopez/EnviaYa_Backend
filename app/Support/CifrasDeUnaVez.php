<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// Cada cifra sigue siendo su subconsulta, pero viajan juntas: lo caro era el viaje, no el conteo.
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
