<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Conjunto\ComplexUnitMembership;
use App\Models\Conjunto\SolicitudDeEntrada;
use App\Services\Conjuntos\UnidadDelConjunto;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Contestan por un apartamento sus residentes con membresía abierta y cuenta activa (ADR-008).
class AutorizacionDelResidente
{
    // «T2» y «torre 2» son la misma puerta; si nadie vive ahí, la unidad no existe y no se crea.
    public function unidad(int $complexId, string $torre, string $apto): ?int
    {
        $id = DB::table('complex_units as cu')
            ->join('complex_towers as ct', 'ct.id', '=', 'cu.tower_id')
            ->where('cu.complex_id', $complexId)
            ->where('ct.code', UnidadDelConjunto::codigoDeTorre($torre))
            ->where('cu.unit_code', UnidadDelConjunto::codigoDeApartamento($apto))
            ->value('cu.id');

        return $id === null ? null : (int) $id;
    }

    /** @return Collection<int, int> ids de usuario */
    public function residentesDe(int $unidadId): Collection
    {
        return DB::table('complex_unit_memberships as m')
            ->join('users as u', 'u.id', '=', 'm.user_id')
            ->join('buyers as b', 'b.user_id', '=', 'm.user_id')
            ->where('m.complex_unit_id', $unidadId)
            ->whereNull('m.ended_at')
            // Sin la confirmación del administrador no le llega la pregunta ni puede contestar.
            ->where('m.confirmation_status', ComplexUnitMembership::CONFIRMADA)
            ->where('u.status', 1)
            ->distinct()
            ->pluck('m.user_id')
            ->map(fn ($id) => (int) $id);
    }

    /** ¿Vive esta persona en el apartamento de la solicitud? */
    public function esResidente(int $userId, SolicitudDeEntrada $s): bool
    {
        return $this->residentesDe($s->complex_unit_id)->contains($userId);
    }
}
