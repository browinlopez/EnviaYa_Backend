<?php

declare(strict_types=1);

namespace App\Services\Negocios;

use App\Models\Owner\Owner;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Support\Facades\DB;

/** Dueños de cada negocio: `business_owners` y la membresía `owner` van juntas (ADR-003). */
class DuenosDelNegocio
{
    public function __construct(private readonly RolesDelUsuario $roles) {}

    public function vincular(int $userId, int $businessId): Owner
    {
        $owner = Owner::firstOrCreate(['user_id' => $userId], ['state' => 1]);

        DB::table('business_owners')->updateOrInsert(
            ['owner_id' => $owner->getKey(), 'business_id' => $businessId],
            ['status' => 1],
        );
        $this->roles->asignar($userId, RolesDelUsuario::NEGOCIO, ['business_id' => $businessId]);

        return $owner;
    }

    public function desvincular(int $ownerId, int $businessId): void
    {
        DB::table('business_owners')->where('owner_id', $ownerId)->where('business_id', $businessId)->delete();

        // La membresía se apaga y no se borra: queda el rastro de quién administró el local.
        DB::table('business_memberships')
            ->where('business_id', $businessId)
            ->where('role_id', $this->roles->idDelRol('business', 'owner'))
            ->where('user_id', DB::table('owners')->where('id', $ownerId)->value('user_id'))
            ->update(['is_active' => false]);
    }

    // Los dueños de un negocio pasan a ser exactamente esos, como el `sync()` de antes.
    /** @param  array<int, int|string>  $ownerIds */
    public function sincronizar(int $businessId, array $ownerIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $ownerIds)));

        foreach (DB::table('business_owners')->where('business_id', $businessId)->pluck('owner_id') as $ownerId) {
            if (! in_array((int) $ownerId, $ids, true)) {
                $this->desvincular((int) $ownerId, $businessId);
            }
        }

        foreach (DB::table('owners')->whereIn('id', $ids)->pluck('user_id') as $userId) {
            $this->vincular((int) $userId, $businessId);
        }
    }

    // Como el panel de propietarios: el dueño queda con esos negocios y cada uno con un solo dueño.
    /** @param  array<int, int|string>  $businessIds */
    public function reasignar(int $ownerId, array $businessIds): void
    {
        $ids = array_values(array_unique(array_map('intval', $businessIds)));
        $userId = (int) DB::table('owners')->where('id', $ownerId)->value('user_id');

        $vinculos = DB::table('business_owners')
            ->where('owner_id', $ownerId)
            ->orWhereIn('business_id', $ids)
            ->get(['owner_id', 'business_id']);

        foreach ($vinculos as $v) {
            if ((int) $v->owner_id !== $ownerId || ! in_array((int) $v->business_id, $ids, true)) {
                $this->desvincular((int) $v->owner_id, (int) $v->business_id);
            }
        }

        foreach ($ids as $businessId) {
            $this->vincular($userId, $businessId);
        }
    }
}
