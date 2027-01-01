<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Con `page`/`per_page`, página y `meta`; sin ellos, lo de siempre con tope, para no romper nada.
final class PaginaOpcional
{
    /** Filas máximas cuando no se pide página. */
    public const TOPE = 1000;

    private const MAXIMO_POR_PAGINA = 200;

    private const POR_PAGINA = 25;

    public static function pide(Request $request): bool
    {
        return $request->has('page') || $request->has('per_page');
    }

    // Sin página, `meta` es null y las filas paran en `$tope` (null: sin tope).
    /**
     * @return array{0: Collection<int, mixed>, 1: array{page: int, per_page: int, total: int, last_page: int}|null}
     */
    public static function filas(Request $request, Builder|EloquentBuilder $q, ?int $tope = self::TOPE): array
    {
        if (! self::pide($request)) {
            return [($tope === null ? $q : $q->limit($tope))->get(), null];
        }

        $porPagina = min(self::MAXIMO_POR_PAGINA, max(1, (int) $request->query('per_page', self::POR_PAGINA)));
        $pagina = max(1, (int) $request->query('page', 1));
        // Sobre una subconsulta: cuenta bien aunque la lista agrupe o traiga subconsultas.
        $total = DB::query()->fromSub((clone $q)->reorder(), 'lista')->count();

        return [$q->forPage($pagina, $porPagina)->get(), [
            'page' => $pagina,
            'per_page' => $porPagina,
            'total' => $total,
            'last_page' => max(1, (int) ceil($total / $porPagina)),
        ]];
    }

    // Las que salían como arreglo suelto lo siguen siendo sin página; con página, `{data, meta}`.
    /** @param  Collection<int, mixed>  $filas */
    public static function lista(Collection $filas, ?array $meta): mixed
    {
        return $meta === null ? $filas->values() : ['data' => $filas->values(), 'meta' => $meta];
    }

    // En las respuestas `{data, summary…}`, `meta` aparece solo cuando se pidió página.
    /**
     * @param  array<string, mixed>  $cuerpo
     * @return array<string, mixed>
     */
    public static function conMeta(array $cuerpo, ?array $meta): array
    {
        return $meta === null ? $cuerpo : $cuerpo + ['meta' => $meta];
    }
}
