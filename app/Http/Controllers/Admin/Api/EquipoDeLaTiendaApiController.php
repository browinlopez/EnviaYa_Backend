<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Negocio\Equipo\BitacoraRequest;
use App\Models\User;
use App\Services\Identidad\RolesDelUsuario;
use App\Services\NegocioDelUsuario;
use App\Services\Negocios\BitacoraDelNegocio;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

// Los administradores de una tienda vistos por soporte: lo que hicieron y quitarles el acceso.
class EquipoDeLaTiendaApiController extends Controller
{
    public function __construct(private readonly RolesDelUsuario $roles, private readonly NegocioDelUsuario $negocios) {}

    public function bitacora(BitacoraRequest $request, int $id): JsonResponse
    {
        $this->existe($id);
        $datos = $request->validated();

        return response()->json(BitacoraDelNegocio::de(
            $id,
            isset($datos['user_id']) ? (int) $datos['user_id'] : null,
            (int) ($datos['pagina'] ?? 1),
            (int) ($datos['por_pagina'] ?? 30),
            $datos['desde'] ?? null,
            $datos['hasta'] ?? null,
        ));
    }

    // Se apaga la membresía, no se borra: la bitácora sigue diciendo quién fue.
    public function desactivar(int $id, int $userId): JsonResponse
    {
        $this->existe($id);

        $apagadas = DB::table('business_memberships')
            ->where('business_id', $id)->where('user_id', $userId)
            ->where('role_id', $this->roles->idDelRol('business', 'manager'))->where('is_active', true)
            ->update(['is_active' => false]);

        abort_if($apagadas === 0, 404, 'Esa persona no administra esta tienda.');

        // Sin otra tienda queda por fuera ya, no cuando se le venza la sesión; igual que lo hace el dueño.
        if ($this->negocios->negociosDelPanel($userId)->isEmpty()) {
            DB::table('personal_access_tokens')->where('tokenable_type', User::class)->where('tokenable_id', $userId)->delete();
        }

        return response()->json(['message' => 'Ya no administra esta tienda.']);
    }

    private function existe(int $id): void
    {
        abort_unless(DB::table('businesses')->where('id', $id)->exists(), 404, 'Negocio no encontrado.');
    }
}
