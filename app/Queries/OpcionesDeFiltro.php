<?php

declare(strict_types=1);

namespace App\Queries;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Solo nombres para filtrar: quien ve un reporte no necesita el NIT ni las ventas de cada negocio.
class OpcionesDeFiltro
{
    /** @return Collection<int, \stdClass> */
    public function negocios(): Collection
    {
        // La ciudad va para que la Torre filtre sin pedir la lista completa de negocios.
        return DB::table('businesses as n')->leftJoin('business_categories as c', 'c.id', '=', 'n.business_category_id')
            ->leftJoin('municipalities as m', 'm.id', '=', 'n.municipality_id')
            ->orderBy('n.name')->get(['n.id', 'n.name', 'c.name as tipo', 'n.municipality_id', 'm.name as municipality_name']);
    }

    /** @return Collection<int, \stdClass> */
    public function conjuntos(): Collection
    {
        return DB::table('residential_complexes as r')->leftJoin('municipalities as m', 'm.id', '=', 'r.municipality_id')
            ->orderBy('r.name')->get(['r.id', 'r.name', 'm.name as municipio']);
    }

    /** @return Collection<int, \stdClass> */
    public function tiposDeNegocio(): Collection
    {
        return DB::table('business_categories')->orderBy('name')->get(['id', 'name']);
    }
}
