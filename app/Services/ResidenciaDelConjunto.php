<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User\UserAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

// Solo autoriza visitas quien el administrador confirmó: decirlo en la app no basta.
class ResidenciaDelConjunto
{
    // Tope de la lista: un conjunto grande que estrena la app no se trae entero.
    public const TOPE = 500;

    /** @return Collection<int, \stdClass> */
    public function porConfirmar(int $complexId): Collection
    {
        return DB::table('user_address as ua')
            ->join('user as u', 'u.user_id', '=', 'ua.user_id')
            ->where('ua.complex_id', $complexId)
            ->where('ua.state', 1)
            ->where('ua.residency_state', UserAddress::RESIDENCIA_PENDIENTE)
            ->orderByRaw('ua.tower IS NULL, ua.tower')
            ->orderByRaw('CAST(ua.apartment AS UNSIGNED), ua.apartment')
            ->limit(self::TOPE)
            ->get(['ua.address_id', 'u.name', 'ua.tower', 'ua.apartment', 'ua.residency_state']);
    }

    // Null si la dirección no es de este conjunto: el administrador no toca la de otro.
    public function decidir(int $complexId, int $addressId, string $estado, int $quienDecide): ?UserAddress
    {
        $direccion = UserAddress::query()
            ->where('address_id', $addressId)
            ->where('complex_id', $complexId)
            ->where('state', 1)
            ->first();

        if (! $direccion) {
            return null;
        }

        if ($direccion->residency_state === $estado) {
            return $direccion;
        }

        // Las otras direcciones de la misma persona en ese apartamento corren la misma suerte.
        UserAddress::query()
            ->where('user_id', $direccion->user_id)
            ->where('complex_id', $complexId)
            ->whereRaw('LOWER(TRIM(tower)) = ?', [mb_strtolower(trim((string) $direccion->tower))])
            ->whereRaw('LOWER(TRIM(apartment)) = ?', [mb_strtolower(trim((string) $direccion->apartment))])
            ->update([
                'residency_state' => $estado,
                'residency_reviewed_by' => $quienDecide,
                'residency_reviewed_at' => now(),
            ]);

        $direccion->refresh();
        $this->avisar($direccion, $estado);

        return $direccion;
    }

    private function avisar(UserAddress $d, string $estado): void
    {
        $conjunto = (string) (DB::table('residential_complexes')->where('complex_id', $d->complex_id)->value('name') ?? 'tu conjunto');
        $puerta = "torre {$d->tower}, apto {$d->apartment}";

        $mensaje = $estado === UserAddress::RESIDENCIA_CONFIRMADA
            ? "La administración de {$conjunto} confirmó que vives en la {$puerta}. Ya puedes autorizar visitas."
            : "La administración de {$conjunto} no confirmó que vivas en la {$puerta}. Si es un error, habla con ellos.";

        Avisos::para(
            $d->user_id,
            $estado === UserAddress::RESIDENCIA_CONFIRMADA ? 'residencia_confirmada' : 'residencia_rechazada',
            $mensaje,
            ['address_id' => $d->address_id, 'complex_id' => $d->complex_id],
        );
    }
}
