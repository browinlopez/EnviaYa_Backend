<?php

declare(strict_types=1);

namespace App\Services\Comercial;

use App\Models\Area;
use App\Models\Marketing\Promoter;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\VinculosDelRol;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

// Con esta cuenta el impulsador entra al panel, y solo abre Captación.
class AccesoDelImpulsador
{
    public function __construct(
        private readonly VinculosDelRol $vinculos,
        private readonly RolesDelUsuario $roles,
    ) {}

    public function crear(int $promoterId, string $correo, string $clave): int
    {
        return DB::transaction(function () use ($promoterId, $correo, $clave) {
            $impulsador = Promoter::query()->lockForUpdate()->findOrFail($promoterId);

            if ($impulsador->user_id !== null) {
                throw ValidationException::withMessages(['email' => 'Este impulsador ya tiene acceso.']);
            }

            $userId = (int) DB::table('users')->insertGetId([
                'name' => $impulsador->name,
                'email' => $correo,
                'password' => Hash::make($clave),
                'status' => 1,
                'qualification' => 0,
                'email_verified_at' => now(),
                'area_id' => Area::where('code', 'impulsadores')->valueOrFail('id'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->vinculos->crearPerfilSiFalta($userId, RolesDelUsuario::ADMIN);
            $this->roles->cambiar($userId, RolesDelUsuario::ADMIN, ['nivel' => Area::NIVEL_GESTOR]);
            $impulsador->forceFill(['user_id' => $userId])->save();

            return $userId;
        });
    }
}
