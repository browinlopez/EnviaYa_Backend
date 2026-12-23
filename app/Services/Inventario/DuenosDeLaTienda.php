<?php

declare(strict_types=1);

namespace App\Services\Inventario;

use Illuminate\Support\Facades\DB;

// A quién le llegan los avisos de la tienda: sus dueños con la membresía activa.
final class DuenosDeLaTienda
{
    /** @return list<int> */
    public static function de(int $negocioId): array
    {
        return DB::table('business_memberships as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.business_id', $negocioId)->where('m.is_active', true)->where('r.name', 'owner')
            ->distinct()->pluck('m.user_id')->map(fn ($id) => (int) $id)->all();
    }
}
