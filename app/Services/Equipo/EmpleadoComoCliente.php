<?php

declare(strict_types=1);

namespace App\Services\Equipo;

use App\Models\Business\BusinessUserAffiliation;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

// ADR-011: administradores y domiciliarios le compran a su tienda como clientes, sin cambiar rol.
class EmpleadoComoCliente
{
    public const ADMINISTRADOR = 'administrador';

    public const DOMICILIARIO = 'domiciliario';

    // Atributo de la petición con el que `mi-tienda` le dice al pedido que es de un empleado.
    public const COMPRA = 'compra_de_empleado';

    public function __construct(private readonly RolesDelUsuario $roles, private readonly VinculosDelRol $vinculos) {}

    public function esEmpleado(int $userId, int $negocioId): bool
    {
        return $this->rolEn($userId, $negocioId) !== null;
    }

    // Quien administra y también reparte en la misma tienda se muestra como administrador.
    public function rolEn(int $userId, int $negocioId): ?string
    {
        return $this->tiendasDe($userId)[$negocioId] ?? null;
    }

    /** @return array<int, string> negocio => rol, solo vínculos activos */
    public function tiendasDe(int $userId): array
    {
        $tiendas = [];

        foreach (DB::table('business_couriers as bc')->join('couriers as c', 'c.id', '=', 'bc.courier_id')
            ->where('c.user_id', $userId)->where('bc.status', 1)->pluck('bc.business_id') as $id) {
            $tiendas[(int) $id] = self::DOMICILIARIO;
        }

        foreach (DB::table('business_memberships')->where('user_id', $userId)->where('is_active', true)
            ->where('role_id', $this->rolAdministrador())->pluck('business_id') as $id) {
            $tiendas[(int) $id] = self::ADMINISTRADOR;
        }

        return $tiendas;
    }

    // Los empleados activos de la tienda, para filtrar en SQL sin traerlos a memoria.
    public function idsDeEmpleados(int $negocioId): Builder
    {
        return DB::table('business_memberships')->select('user_id')
            ->where('business_id', $negocioId)->where('is_active', true)->where('role_id', $this->rolAdministrador())
            ->union(DB::table('business_couriers as bc')->join('couriers as c', 'c.id', '=', 'bc.courier_id')
                ->select('c.user_id')->where('bc.business_id', $negocioId)->where('bc.status', 1));
    }

    // Idempotente: la ficha de comprador no toca `user_roles`, así la app le sigue mostrando su rol.
    public function vincular(int $userId, int $negocioId): void
    {
        $this->vinculos->crearPerfilSiFalta($userId, RolesDelUsuario::COMPRADOR);

        $afiliacion = BusinessUserAffiliation::firstOrNew(['business_id' => $negocioId, 'user_id' => $userId]);

        if (! $afiliacion->exists || ! $afiliacion->is_employee) {
            $afiliacion->is_employee = true;
            $afiliacion->save();
        }
    }

    // La afiliación, el cupo y la deuda se quedan: lo que debe no se borra al salir del equipo.
    public function desvincular(int $userId, int $negocioId): void
    {
        BusinessUserAffiliation::where('business_id', $negocioId)->where('user_id', $userId)
            ->where('is_employee', true)->get()
            ->each(fn (BusinessUserAffiliation $a) => $a->forceFill(['is_employee' => false])->save());
    }

    // Deja la marca igual a los vínculos activos: sirve después de cualquier cambio en el equipo.
    public function sincronizar(int $userId): void
    {
        $tiendas = $this->tiendasDe($userId);

        DB::transaction(function () use ($userId, $tiendas) {
            foreach ($tiendas as $negocioId => $rol) {
                $this->vincular($userId, $negocioId);
            }

            $sobran = BusinessUserAffiliation::where('user_id', $userId)->where('is_employee', true)
                ->whereNotIn('business_id', array_keys($tiendas))->pluck('business_id');

            foreach ($sobran as $negocioId) {
                $this->desvincular($userId, (int) $negocioId);
            }
        });
    }

    public function sincronizarDomiciliario(int $courierId): void
    {
        $userId = DB::table('couriers')->where('id', $courierId)->value('user_id');

        if ($userId !== null) {
            $this->sincronizar((int) $userId);
        }
    }

    private function rolAdministrador(): int
    {
        return $this->roles->idDelRol('business', 'manager');
    }
}
