<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

// ADR-011: marca como clientes a los empleados que ya había; se puede repetir sin daño.
class EmpleadosComoClientes extends Command
{
    protected $signature = 'equipo:empleados-como-clientes';

    protected $description = 'Afilia a cada administrador y domiciliario de tienda como cliente empleado de su tienda';

    public function handle(EmpleadoComoCliente $empleados, RolesDelUsuario $roles): int
    {
        // También quien tiene la marca sin vínculo activo: así se le quita la que ya no le toca.
        $personas = DB::table('business_memberships')->where('role_id', $roles->idDelRol('business', 'manager'))
            ->where('is_active', true)->select('user_id')
            ->union(DB::table('business_couriers as bc')->join('couriers as c', 'c.id', '=', 'bc.courier_id')
                ->where('bc.status', 1)->select('c.user_id'))
            ->union(DB::table('business_customers')->where('is_employee', true)->select('user_id'))
            ->pluck('user_id');

        foreach ($personas as $userId) {
            $empleados->sincronizar((int) $userId);
        }

        $this->info("Listo: {$personas->count()} personas revisadas.");

        return self::SUCCESS;
    }
}
