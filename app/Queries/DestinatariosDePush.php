<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class DestinatariosDePush
{
    /** @param  array<string, mixed>  $s */
    public static function consulta(array $s): Builder
    {
        $q = DB::table('users as u')->where('u.status', 1)->whereNull('u.deleted_at');

        // El rol de la app no es una columna: se calcula con la prioridad del inicio de sesión.
        if (! empty($s['roles'])) {
            $q->whereIn(DB::raw(RolesDelUsuario::sqlDelRol('u.id')), array_map('intval', $s['roles']));
        }

        // EXISTS y no join: con varias direcciones la misma persona contaría varias veces.
        if (! empty($s['municipalities'])) {
            $q->whereExists(fn ($sub) => $sub->from('user_addresses as ua')
                ->whereColumn('ua.user_id', 'u.id')
                ->whereIn('ua.municipality_id', array_map('intval', $s['municipalities']))
                ->selectRaw('1'));
        }

        // Quien vive ahí hoy, confirmado: el que se mudó o no confirmaron no recibe lo del conjunto.
        if (! empty($s['complexes'])) {
            $q->whereExists(fn ($sub) => $sub->from('complex_unit_memberships as m')
                ->join('complex_units as cu', 'cu.id', '=', 'm.complex_unit_id')
                ->whereColumn('m.user_id', 'u.id')
                ->whereNull('m.ended_at')->where('m.confirmation_status', 'confirmed')
                ->whereIn('cu.complex_id', array_map('intval', $s['complexes']))
                ->selectRaw('1'));
        }

        if (! empty($s['only_with_orders'])) {
            $q->whereExists(fn ($sub) => $sub->fromSub(PedidosComoAntes::consulta(), 'o')
                ->join('buyers as bo', 'bo.id', '=', 'o.buyer_id')
                ->whereColumn('bo.user_id', 'u.id')
                ->selectRaw('1'));
        }

        return $q;
    }
}
