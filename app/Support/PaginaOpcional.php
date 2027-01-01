<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as Consulta;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Paginación a pedido: sin parámetros, cada lista responde como siempre (la app no se actualiza).
final class PaginaOpcional
{
    /** Filas máximas cuando el panel de la central no pide página. */
    public const TOPE = 1000;

    public const POR_PAGINA = 25;

    // La tienda y la app, hasta 100; el panel de la central, hasta 200.
    public const MAXIMO = 100;

    private const MAXIMO_POR_PAGINA = 200;

    // Panel de la central (/v1/admin): `page` o `per_page` piden página.
    public static function pide(Request $request): bool
    {
        return $request->has('page') || $request->has('per_page');
    }

    // Tienda y app: solo `per_page` o `cursor`; `page` solo no cambia la respuesta de la app publicada.
    public static function pideTanda(Request $request): bool
    {
        return $request->has('per_page') || $request->has('cursor');
    }

    public static function pideCursor(Request $request): bool
    {
        return $request->has('cursor');
    }

    public static function tamano(Request $request): int
    {
        $pedido = (int) $request->input('per_page', self::POR_PAGINA);

        return min(self::MAXIMO, max(1, $pedido ?: self::POR_PAGINA));
    }

    public static function numero(Request $request): int
    {
        return max(1, (int) $request->input('page', 1));
    }

    // Una página de la consulta, ya ordenada por quien llama. `total` se cuenta sobre todo lo filtrado.
    /**
     * @template TModelo of Model
     *
     * @param  EloquentBuilder<TModelo>  $consulta
     * @return array{data: EloquentCollection<int, TModelo>, meta: array<string, int|bool>}
     */
    public static function porPaginas(Request $request, EloquentBuilder $consulta): array
    {
        $porPagina = self::tamano($request);
        $pagina = self::numero($request);
        // El mismo conteo que usa `paginate()`: sin orden y bien con GROUP BY.
        $total = (clone $consulta)->toBase()->getCountForPagination();

        return [
            'data' => (clone $consulta)->forPage($pagina, $porPagina)->get(),
            'meta' => self::metaDePagina($pagina, $porPagina, $total),
        ];
    }

    // La misma página sobre una lista que ya está en memoria y en su orden.
    /**
     * @param  Collection<int, mixed>  $lista
     * @return array{data: list<mixed>, meta: array<string, int|bool>}
     */
    public static function deLista(Request $request, Collection $lista): array
    {
        $porPagina = self::tamano($request);
        $pagina = self::numero($request);

        return [
            'data' => $lista->forPage($pagina, $porPagina)->values()->all(),
            'meta' => self::metaDePagina($pagina, $porPagina, $lista->count()),
        ];
    }

    // Por cursor sobre columnas únicas en conjunto (la última, el id), en el orden de la consulta.
    /** @return array{data: list<mixed>, meta: array<string, mixed>} */
    public static function porCursor(Request $request, Consulta $consulta, ?callable $fila = null): array
    {
        $porPagina = self::tamano($request);
        $cursor = Cursor::fromEncoded((string) $request->input('cursor', ''));
        // Con modelos el cursor pierde los microsegundos de la fecha: se pagina sobre las filas crudas.
        $base = $consulta instanceof EloquentBuilder ? $consulta->toBase() : $consulta;
        $pagina = $base->cursorPaginate($porPagina, ['*'], 'cursor', $cursor);
        $filas = collect($pagina->items());
        if ($consulta instanceof EloquentBuilder) {
            $filas = $consulta->getModel()->hydrate($filas->map(fn ($f) => (array) $f)->all())->load($consulta->getEagerLoads());
        }

        return self::armar($filas, $fila, [
            'per_page' => $porPagina,
            'next_cursor' => $pagina->nextCursor()?->encode(),
            'has_more' => $pagina->hasMorePages(),
        ]);
    }

    /** @return array<string, int|bool> */
    public static function metaDePagina(int $pagina, int $porPagina, int $total): array
    {
        $meta = self::metaDelPanel($pagina, $porPagina, $total);

        return $meta + ['has_more' => $pagina < $meta['last_page']];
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

        return [$q->forPage($pagina, $porPagina)->get(), self::metaDelPanel($pagina, $porPagina, $total)];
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

    /** @return array{page: int, per_page: int, total: int, last_page: int} */
    private static function metaDelPanel(int $pagina, int $porPagina, int $total): array
    {
        return ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => max(1, (int) ceil($total / $porPagina))];
    }

    /**
     * @param  Collection<int, mixed>  $filas
     * @param  array<string, mixed>  $meta
     * @return array{data: list<mixed>, meta: array<string, mixed>}
     */
    private static function armar(Collection $filas, ?callable $fila, array $meta): array
    {
        return ['data' => ($fila ? $filas->map($fila) : $filas)->values()->all(), 'meta' => $meta];
    }
}
