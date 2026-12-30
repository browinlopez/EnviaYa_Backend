<?php

declare(strict_types=1);

namespace App\Queries;

use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LAS LECTURAS DE RESIDENTES DE UN CONJUNTO.
 *
 * §12 pide las consultas complejas en `Queries/`. Esto eran tres consultas con
 * cinco uniones —una de ellas con condición extra en el `ON`—, dos filtros
 * opcionales, dos `orderByRaw` y un recorrido del libro de entradas, dentro de
 * `Conjunto\ResidentesController`.
 *
 * TODO FILTRADO POR EL CONJUNTO DE LA SESIÓN, que es lo que §12 exige de una
 * Query: «filtran en SQL por tenant/usuario». El `complex_id` llega como
 * argumento y lo resuelve el middleware `conjunto`, nunca el cliente.
 */
class ResidentesDelConjunto
{
    /**
     * El detalle paginable: cada residente con su torre y su apartamento.
     *
     * `sin` como torre es la de quienes se registraron antes de que el campo
     * existiera: no es un valor, es su ausencia.
     *
     * `stdClass` y no `object`: los genéricos de `Collection` son INVARIANTES.
     *
     * @return Collection<int, stdClass>
     */
    public function detalle(int $complexId, ?string $torre = null, ?string $buscar = null): Collection
    {
        // Residentes con membresía abierta en un apartamento (ADR-008 §1).
        $consulta = DB::table('v_complex_active_residents as r')
            ->where('r.complex_id', $complexId)
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('buyers as b', 'b.user_id', '=', 'r.user_id');

        if ($torre) {
            if ($torre === 'sin') {
                $consulta->whereNull('r.tower_code');
            } else {
                $consulta->where('r.tower_code', $torre);
            }
        }

        if ($buscar) {
            $consulta->where(function ($q) use ($buscar) {
                // Escapado: un `%` o un `_` del buscador no son comodines.
                Like::contiene($q, 'u.name', $buscar);
                Like::contiene($q, 'r.unit_code', $buscar, 'or');
            });
        }

        return $consulta
            ->orderByRaw('LENGTH(r.tower_code), r.tower_code, LENGTH(r.unit_code), r.unit_code')
            ->select(['b.id as buyer_id', 'u.name', 'r.tower_code as tower', 'r.unit_code as apartment', 'b.status as state'])
            // La dirección activa con la que el panel confirma o quita al residente.
            ->selectRaw("CASE r.confirmation_status WHEN 'confirmed' THEN 'confirmada' WHEN 'rejected' THEN 'rechazada'"
                ." ELSE 'pendiente' END as residency_state")
            ->selectRaw('(SELECT MAX(a.id) FROM user_addresses a WHERE a.user_id = r.user_id'
                .' AND a.complex_unit_id = r.complex_unit_id AND a.status = 1) as address_id')
            ->limit(5000)
            ->get();
    }

    /**
     * Los vecinos del conjunto, para agrupar por torre.
     *
     * @return Collection<int, stdClass>
     */
    public function vecinos(int $complexId): Collection
    {
        // `buyer_id` solo sirve para contar personas: aquí es la cuenta del residente.
        return DB::table('v_complex_active_residents as r')
            ->where('r.complex_id', $complexId)
            ->get(['r.user_id as buyer_id', 'r.tower_code as tower', 'r.unit_code as apartment', 'r.started_at as created_at',
                'r.confirmation_status']);
    }

    /** Cuántas torres y cuántos apartamentos por torre tiene el conjunto. */
    public function formaDelConjunto(int $complexId): ?object
    {
        return DB::table('residential_complexes')
            ->where('id', $complexId)
            ->first(['towers_count', 'apartments_per_tower']);
    }

    /**
     * Domicilios de la plataforma que entraron por la portería, por puerta.
     *
     * Sale del libro de entradas: cada entrada de un domiciliario guarda a qué
     * torre y apartamento iba cada pedido. Se recorre en PHP porque el destino
     * vive dentro del JSON de la entrada, y leerlo en SQL ataría la consulta a
     * un motor.
     *
     * @return array<string, array{n:int, ultimo:?string}>
     */
    public function domiciliosPorPuerta(int $complexId, CarbonImmutable $desde, ?CarbonImmutable $hasta = null): array
    {
        // La puerta de cada pedido que entró por la portería es la copia de la dirección en la venta.
        $filas = DB::table('complex_entries as e')
            ->join('complex_entry_sales as ces', 'ces.complex_entry_id', '=', 'e.id')
            ->join('sale_addresses as sa', 'sa.sale_id', '=', 'ces.sale_id')
            ->where('e.complex_id', $complexId)
            ->where('e.kind', LibroDeLaPorteria::clase('domiciliario'))
            ->where('e.created_at', '>=', $desde)
            ->when($hasta, fn ($q) => $q->where('e.created_at', '<=', $hasta))
            ->whereNotNull('sa.tower')
            ->where('sa.tower', '<>', '')
            ->groupBy('sa.tower', 'sa.apartment')
            ->get(['sa.tower', 'sa.apartment', DB::raw('COUNT(*) as n'), DB::raw('MAX(e.created_at) as ultimo')]);

        $puertas = [];
        foreach ($filas as $f) {
            $puertas[$this->puerta($f->tower, $f->apartment ?? '')] = [
                'n' => (int) $f->n,
                'ultimo' => CarbonImmutable::parse((string) $f->ultimo)->format('Y-m-d H:i:s'),
            ];
        }

        return $puertas;
    }

    /** La clave de una puerta: torre y apartamento. */
    public function puerta($torre, $apto): string
    {
        return trim((string) $torre).'|'.trim((string) $apto);
    }
}
