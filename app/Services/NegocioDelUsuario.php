<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Business;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Qué negocios administra una persona.
 *
 * La cadena de propiedad tiene tres saltos y está escrita a mano en varios
 * sitios del proyecto:
 *
 *     user  →  owner (owner.user_id)  →  owner_busines  →  business
 *
 * Cada vez que alguien la reescribe hay una oportunidad de olvidarse de un
 * salto, y olvidarse acá no da un error: da los datos de otro. Por eso vive en
 * un solo sitio.
 *
 * Un tendero puede tener MÁS DE UN negocio —hoy mismo hay dos así en la base—,
 * de modo que esto devuelve una lista y no un identificador. La app móvil se
 * queda con `businesses[0]` y nunca deja administrar el segundo; el panel no
 * repite esa limitación.
 */
class NegocioDelUsuario
{
    /**
     * Los negocios de esta persona, ordenados por nombre.
     *
     * Ordenados y no en el orden que devuelva la base: el selector del panel
     * los enseña en una lista, y una lista que cambia de orden entre recargas
     * hace que la gente elija el equivocado por costumbre.
     */
    public function negociosDe(?int $userId): Collection
    {
        if (! $userId) {
            return collect();
        }

        // La membresía activa de dueño es la misma que le da el rol 2 (ADR-003): una sola fuente.
        return Business::query()
            ->whereIn('id', $this->membresias($userId)->select('m.business_id'))
            ->orderBy('name')
            ->get();
    }

    /**
     * ¿Puede esta persona administrar este negocio?
     *
     * Con EXISTS y no contando: `owner_busines` no tiene índice único, así que
     * una fila duplicada haría que un conteo diera dos y una comparación con
     * uno fallara. Lo único que importa acá es si hay al menos una.
     */
    public function administra(?int $userId, $businessId): bool
    {
        if (! $userId || ! $businessId) {
            return false;
        }

        return $this->membresias($userId)->where('m.business_id', (int) $businessId)->exists();
    }

    public const DUENO = 'dueno';

    public const ADMINISTRADOR = 'administrador';

    /** Los negocios a los que entra por el panel, como dueño o administrador, con su rol. */
    public function negociosDelPanel(?int $userId): Collection
    {
        $roles = $this->rolesPorNegocio($userId);

        if ($roles === []) {
            return collect();
        }

        return Business::query()->whereIn('id', array_keys($roles))->orderBy('name')->get()
            // Como original: si alguien guarda el negocio, el rol no viaja como si fuera una columna.
            ->each(fn (Business $b) => $b->setAttribute('rol_en_negocio', $roles[(int) $b->id])
                ->syncOriginalAttribute('rol_en_negocio'));
    }

    /** Dueño, administrador o nada; quien es las dos cosas en la misma tienda cuenta como dueño. */
    public function rolEn(?int $userId, $businessId): ?string
    {
        return $businessId ? ($this->rolesPorNegocio($userId)[(int) $businessId] ?? null) : null;
    }

    /** Dueño o administrador activo: para lo que comparten, no para lo que es solo del dueño. */
    public function entraAlPanel(?int $userId, $businessId): bool
    {
        return $this->rolEn($userId, $businessId) !== null;
    }

    /** @return array<int, string> */
    private function rolesPorNegocio(?int $userId): array
    {
        if (! $userId) {
            return [];
        }

        $roles = app(RolesDelUsuario::class);
        $dueno = $roles->idDelRol('business', 'owner');
        $filas = DB::table('business_memberships')
            ->where('user_id', $userId)->where('is_active', true)
            ->whereIn('role_id', [$dueno, $roles->idDelRol('business', 'manager')])
            ->get(['business_id', 'role_id']);

        $porNegocio = [];
        foreach ($filas as $f) {
            $id = (int) $f->business_id;
            if ((int) $f->role_id === $dueno || ! isset($porNegocio[$id])) {
                $porNegocio[$id] = (int) $f->role_id === $dueno ? self::DUENO : self::ADMINISTRADOR;
            }
        }

        return $porNegocio;
    }

    // Al administrador que el dueño desactivó, el login le dice de qué tienda, no «es del panel».
    public function tiendaQueDejo(int $userId): ?string
    {
        if ($this->rolesPorNegocio($userId) !== []) {
            return null;
        }

        $nombre = DB::table('business_memberships as m')
            ->join('businesses as b', 'b.id', '=', 'm.business_id')
            ->where('m.user_id', $userId)->where('m.is_active', false)
            ->where('m.role_id', app(RolesDelUsuario::class)->idDelRol('business', 'manager'))
            ->orderByDesc('m.id')
            ->value('b.name');

        return $nombre === null ? null : (string) $nombre;
    }

    private function membresias(int $userId): Builder
    {
        return DB::table('business_memberships as m')
            ->where('m.user_id', $userId)
            ->where('m.is_active', true)
            ->where('m.role_id', app(RolesDelUsuario::class)->idDelRol('business', 'owner'));
    }
}
