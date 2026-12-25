<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Conjunto\ComplexStaff;
use App\Support\PeriodoDelListado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * EL LISTADO DE CONJUNTOS DEL PANEL INTERNO.
 *
 * §12 pide las consultas complejas en `Queries/` y esto era el caso más claro
 * de los nueve candidatos: TRES consultas que se cruzan en memoria, un
 * `GROUP BY` de veinte columnas y una transformación encima, todo dentro de
 * `ConjuntosApiController::complexes()`.
 *
 * NO CAMBIA NI UNA COMA. Se mueve con sus cuatro comentarios, y los cuatro
 * cuentan un error ya cometido: por qué el COUNT necesita alias, por qué las
 * columnas van también en el GROUP BY con `ONLY_FULL_GROUP_BY`, por qué el
 * administrador se cruza en memoria y no con un cuarto join, y qué pasa
 * cuando un conjunto no tiene a nadie.
 */
class ConjuntosDelPanel
{
    /**
     * Cada conjunto con su municipio, sus residentes, su administrador y
     * cuántos celadores tiene.
     *
     * `stdClass` y no `object`: los genericos de `Collection` son
     * INVARIANTES, asi que `Collection<int, object>` NO acepta un
     * `Collection<int, stdClass>` aunque un stdClass sea un object. Es la
     * misma trampa que `TorreDeControlController::ultimaPosicion()`.
     *
     * @return Collection<int, stdClass>
     */
    /** @param  array{desde: ?string, hasta: ?string}|null  $periodo  Fecha de alta del conjunto. */
    public function listado(?array $periodo = null): Collection
    {
        /*
         * El administrador de cada conjunto y cuantos celadores tiene, en dos
         * consultas planas que se cruzan en memoria. `complex_staff` es la
         * tabla que dice CUAL conjunto es de quien: sin fila ahi, una cuenta
         * con rol 5 entra al panel de aliados y no ve absolutamente nada.
         */
        $duenos = DB::table('complex_staff as cs')
            ->join('users as u', 'u.id', '=', 'cs.user_id')
            ->where('cs.role', ComplexStaff::DUENO)
            ->get(['cs.complex_id', 'u.id as user_id', 'u.name', 'u.email', 'u.status as state'])
            ->keyBy('complex_id');

        $celadores = DB::table('complex_staff')
            ->where('role', ComplexStaff::CELADOR)
            ->where('is_active', true)
            ->groupBy('complex_id')
            // El COUNT necesita un alias propio: `pluck` pide la columna por
            // nombre y una expresión cruda no lo tiene, así que devolvía cero
            // para todos los conjuntos.
            ->selectRaw('complex_id, COUNT(*) as total')
            ->pluck('total', 'complex_id');

        // Residentes: los de membresía abierta en algún apartamento (ADR-008 §1).
        $residentes = DB::table('v_complex_active_residents')
            ->groupBy('complex_id')
            ->selectRaw('complex_id, COUNT(DISTINCT user_id) as total')
            ->pluck('total', 'complex_id');

        // Los que esperan confirmación: la lista avisa dónde hay que decidir.
        $pendientes = DB::table('v_complex_active_residents')
            ->where('confirmation_status', 'pending')
            ->groupBy('complex_id')
            ->selectRaw('complex_id, COUNT(DISTINCT user_id) as total')
            ->pluck('total', 'complex_id');

        return PeriodoDelListado::aplicar(DB::table('residential_complexes as rc'), $periodo, 'rc.created_at')
            ->leftJoin('municipalities as m', 'm.id', '=', 'rc.municipality_id')
            ->leftJoin('departments as dp', 'dp.id', '=', 'm.department_id')
            ->orderBy('rc.name')
            ->get([
                'rc.id as complex_id', 'rc.name', 'rc.address', 'rc.status as state', 'rc.people_count',
                'rc.latitude', 'rc.longitude', 'rc.municipality_id',
                'rc.towers_count', 'rc.apartments_per_tower',
                'rc.photo', 'rc.phone', 'rc.email', 'rc.admin_name', 'rc.tax_id as nit',
                'rc.gate_notes', 'rc.requires_authorization as require_authorization', 'rc.created_at',
                'm.name as municipality_name', 'dp.id as department_id', 'dp.name as department_name',
            ])
            ->map(function ($c) use ($duenos, $celadores, $residentes, $pendientes) {
                $d = $duenos[$c->complex_id] ?? null;

                $c->admin_user_id = $d->user_id ?? null;
                $c->admin_email = $d->email ?? null;
                $c->admin_account = $d->name ?? null;
                $c->admin_active = $d ? (bool) $d->state : null;
                $c->guards_count = $celadores[$c->complex_id] ?? 0;
                $c->residents_count = (int) ($residentes[$c->complex_id] ?? 0);
                $c->pending_residents_count = (int) ($pendientes[$c->complex_id] ?? 0);

                return $c;
            });
    }
}
