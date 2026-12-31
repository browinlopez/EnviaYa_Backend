<?php

declare(strict_types=1);

namespace App\Services\Conjuntos;

use App\Models\User\UserAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

// Dónde vive la persona: una sola, y pedir a otra dirección no la cambia.
class DireccionPrincipal
{
    private const MINUTOS_DE_UNA_EDICION = 5;

    public function __construct(private readonly ResidenciaDelVecino $residencia) {}

    /** @param array<string, mixed> $datos */
    public function agregar(int $userId, array $datos, bool $viveAhi = false, ?int $reemplaza = null): UserAddress
    {
        $nueva = DB::transaction(function () use ($userId, $datos, $viveAhi, $reemplaza) {
            $this->bloquear($userId);
            $nueva = UserAddress::create($datos + ['user_id' => $userId]);
            $anterior = $reemplaza ? $this->activa($userId, $reemplaza) : null;

            if ($viveAhi || $anterior?->is_primary) {
                $this->marcar($nueva);
            }
            $anterior?->refresh()->update(['state' => false]);

            return $nueva;
        });

        // La app publicada edita en dos pasos: agrega la nueva y enseguida borra la anterior.
        Cache::put($this->clave($userId), (int) $nueva->getKey(), now()->addMinutes(self::MINUTOS_DE_UNA_EDICION));

        return $nueva;
    }

    public function poner(int $userId, int $direccionId): ?UserAddress
    {
        return DB::transaction(function () use ($userId, $direccionId) {
            $this->bloquear($userId);
            $direccion = $this->activa($userId, $direccionId);
            if ($direccion && ! $direccion->is_primary) {
                $this->marcar($direccion);
            }

            return $direccion;
        });
    }

    public function retirar(UserAddress $direccion): void
    {
        DB::transaction(function () use ($direccion) {
            $userId = (int) $direccion->user_id;
            $this->bloquear($userId);
            $direccion->refresh();

            if ($direccion->is_primary) {
                $id = (int) Cache::get($this->clave($userId), 0);
                $sucesora = $id !== (int) $direccion->getKey() ? $this->activa($userId, $id) : null;
                if ($sucesora) {
                    $this->marcar($sucesora);
                    $direccion->refresh();
                }
            }

            $direccion->update(['state' => false]);
        });
    }

    // La marca pasa antes de sincronizar: el mismo apartamento conserva su confirmación.
    private function marcar(UserAddress $direccion): void
    {
        $userId = (int) $direccion->user_id;
        DB::table('user_addresses')->where('user_id', $userId)->where('is_primary', true)->update(['is_primary' => false]);
        DB::table('user_addresses')->where('id', $direccion->getKey())->update(['is_primary' => true]);
        $direccion->refresh();
        $this->residencia->sincronizar($userId);
    }

    private function activa(int $userId, int $id): ?UserAddress
    {
        return UserAddress::whereKey($id)->where('user_id', $userId)->where('status', 1)->first();
    }

    // Dos peticiones a la vez no dejan dos principales ni chocan con el índice.
    private function bloquear(int $userId): void
    {
        DB::table('users')->where('id', $userId)->lockForUpdate()->value('id');
    }

    private function clave(int $userId): string
    {
        return "direccion:recien-agregada:{$userId}";
    }
}
