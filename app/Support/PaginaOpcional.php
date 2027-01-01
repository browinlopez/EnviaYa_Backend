<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Database\Query\Builder as Consulta;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Collection;

/**
 * PAGINACIÓN A PEDIDO PARA LAS LISTAS DE LA TIENDA Y DE LA APP.
 *
 * La app publicada no se puede actualizar hasta enero: sin `per_page` ni
 * `cursor` cada lista responde exactamente como antes. Con ellos, la lista va
 * en `data` y la página en `meta`; el resto de claves de la respuesta se quedan
 * donde estaban.
 *
 *  - Por páginas: `per_page` (1 a 100, 25 si viene vacío) y `page` (desde 1).
 *    `meta` = {page, per_page, total, last_page, has_more}.
 *  - Por cursor, para lo que crece por arriba (mensajes, avisos, bitácora):
 *    `cursor` (vacío la primera vez) y `per_page`. `meta` = {per_page,
 *    next_cursor, has_more}; `next_cursor` es opaco y es null al final.
 */
final class PaginaOpcional
{
    public const POR_PAGINA = 25;

    public const MAXIMO = 100;

    /** Si el cliente pidió página o cursor. Sin eso, la respuesta de siempre. */
    public static function pide(Request $request): bool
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

    /**
     * Una página de la consulta, ya ordenada por quien llama. `total` se cuenta sobre todo lo filtrado.
     *
     * @return array{data: list<mixed>, meta: array<string, int|bool>}
     */
    public static function porPaginas(Request $request, Consulta $consulta, ?callable $fila = null): array
    {
        $porPagina = self::tamano($request);
        $pagina = self::numero($request);
        // El mismo conteo que usa `paginate()`: sin orden y bien con GROUP BY.
        $base = $consulta instanceof EloquentBuilder ? $consulta->toBase() : $consulta;
        $total = (clone $base)->getCountForPagination();
        $filas = (clone $consulta)->forPage($pagina, $porPagina)->get();

        return self::armar($filas, $fila, self::metaDePagina($pagina, $porPagina, $total));
    }

    /**
     * La misma página sobre una lista que ya está en memoria y en su orden.
     *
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

    /**
     * Por cursor sobre columnas únicas en conjunto (la última siempre el id), en el orden que trae la consulta.
     *
     * @return array{data: list<mixed>, meta: array<string, mixed>}
     */
    public static function porCursor(Request $request, Consulta $consulta, ?callable $fila = null): array
    {
        $porPagina = self::tamano($request);
        $cursor = Cursor::fromEncoded((string) $request->input('cursor', ''));
        // Con modelos, el cursor toma la fecha ya convertida y pierde los microsegundos: se pagina sobre las filas crudas.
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
        $ultima = max(1, (int) ceil($total / $porPagina));

        return ['page' => $pagina, 'per_page' => $porPagina, 'total' => $total, 'last_page' => $ultima, 'has_more' => $pagina < $ultima];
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
