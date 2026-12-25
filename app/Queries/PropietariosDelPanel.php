<?php

declare(strict_types=1);

namespace App\Queries;

use App\Support\PeriodoDelListado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LAS LECTURAS DE PROPIETARIOS DEL PANEL INTERNO.
 *
 * §12 pide las consultas complejas en `Queries/` y §21 concreta el caso: un
 * listado con varias relaciones y un agregado. Esto eran dos consultas con
 * cinco uniones y un `groupBy`, más el reparto en memoria, escritas dentro de
 * `PropietariosApiController`.
 *
 * NO CAMBIA NI UNA COMA. Se mueven con sus comentarios, que es lo que las
 * hace mantenibles: los dos cuentan por qué la consulta es así y no de la
 * forma obvia.
 */
class PropietariosDelPanel
{
    // Estado «entregado»; público porque en la V3 aún no filtra nada hasta pasar los pedidos.
    public function __construct(public readonly int $entregado) {}

    /**
     * Cada propietario con sus negocios y lo que han vendido.
     *
     * `stdClass` y no `object`: los genericos de `Collection` son
     * INVARIANTES, asi que `Collection<int, object>` NO acepta un
     * `Collection<int, stdClass>` aunque un stdClass sea un object. Es la
     * misma trampa que `TorreDeControlController::ultimaPosicion()`.
     *
     * @return Collection<int, stdClass>
     */
    /** @param  array{desde: ?string, hasta: ?string}|null  $periodo  Fecha de registro de la cuenta. */
    public function listado(?array $periodo = null): Collection
    {
        $propietarios = PeriodoDelListado::aplicar(DB::table('owners as o'), $periodo, 'u.created_at')
            ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
            // `document_types` usa `id` como llave y guarda el rótulo en
            // `name_es` / `name_en`; no tiene columna `name`.
            ->leftJoin('document_types as dt', 'dt.id', '=', 'o.document_type_id')
            ->orderBy('u.name')
            ->get([
                'o.id as owner_id', 'o.user_id', 'o.document_type_id', 'o.document_number',
                'o.birth_date as birthdate', 'o.contact_secondary', 'o.notes', 'o.status as state', 'o.profile_photo',
                'u.name', 'u.email', 'u.phone', 'u.address',
                'u.status as account_state', 'u.created_at',
                'dt.code as document_type',
            ]);

        // En una consulta aparte y repartidos en memoria; lo vendido, igual que en el listado de negocios.
        $negocios = DB::table('business_owners as ob')
            ->leftJoin('businesses as b', 'b.id', '=', 'ob.business_id')
            ->leftJoinSub(
                DB::table('sales')->where('sales.status', 'completed')->groupBy('sales.business_id')
                    ->select('sales.business_id')
                    ->selectRaw('SUM('.VentasDelNegocio::IMPORTE_APP.') as ventas'),
                'vt', 'vt.business_id', '=', 'b.id'
            )
            ->orderBy('b.name')
            ->get([
                'ob.owner_id', 'b.id as busines_id', 'b.name',
                DB::raw('COALESCE(vt.ventas, 0) as revenue'),
            ])
            ->groupBy('owner_id');

        return $propietarios->map(function ($p) use ($negocios) {
            $suyos = $negocios[$p->owner_id] ?? collect();
            $p->businesses = $suyos->values();
            $p->businesses_count = $suyos->count();
            $p->business_ids = $suyos->pluck('busines_id')->filter()->values();
            $p->revenue = round($suyos->sum('revenue'), 2);

            return $p;
        });
    }

    /** Tipos de documento y negocios libres, para los selectores de la ficha. */
    public function opcionesDeLaFicha(): array
    {
        return [
            'document_types' => DB::table('document_types')
                ->orderBy('id')
                ->get(['id', 'code', DB::raw('name_es as name')]),
            'businesses' => DB::table('businesses as b')
                ->leftJoin('business_owners as ob', 'ob.business_id', '=', 'b.id')
                ->leftJoin('owners as o', 'o.id', '=', 'ob.owner_id')
                ->leftJoin('users as u', 'u.id', '=', 'o.user_id')
                ->orderBy('b.name')
                ->get([
                    'b.id as busines_id', 'b.name', 'b.address', DB::raw('b.is_active::int as state'),
                    'ob.owner_id as current_owner_id',
                    'u.name as current_owner_name',
                ]),
        ];
    }
}
