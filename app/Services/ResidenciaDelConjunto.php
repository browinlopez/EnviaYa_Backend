<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Conjunto\ComplexUnitMembership;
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
        return DB::table('v_complex_active_residents as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.complex_id', $complexId)
            ->where('r.confirmation_status', ComplexUnitMembership::PENDIENTE)
            ->orderByRaw('LENGTH(r.tower_code), r.tower_code, LENGTH(r.unit_code), r.unit_code')
            ->limit(self::TOPE)
            ->selectRaw('(SELECT MAX(a.id) FROM user_addresses a WHERE a.user_id = r.user_id'
                .' AND a.complex_unit_id = r.complex_unit_id AND a.status = 1) as address_id')
            ->addSelect(['u.name', 'r.tower_code as tower', 'r.unit_code as apartment'])
            ->selectRaw("'pendiente' as residency_state")
            ->get()
            ->map(function ($f) {
                $f->address_id = $f->address_id === null ? null : (int) $f->address_id;

                return $f;
            });
    }

    /** @return array<int, string> unidad => estado en la API */
    public function estadosDe(int $userId): array
    {
        return ComplexUnitMembership::where('user_id', $userId)
            ->whereNull('ended_at')
            ->pluck('confirmation_status', 'complex_unit_id')
            ->map(fn ($e) => ComplexUnitMembership::EN_LA_API[$e] ?? null)
            ->all();
    }

    // Null si la dirección no es de este conjunto: el administrador no toca la de otro.
    public function decidir(int $complexId, int $addressId, string $estado, int $quienDecide): ?ComplexUnitMembership
    {
        $direccion = UserAddress::query()
            ->where('id', $addressId)
            ->where('complex_id', $complexId)
            ->where('status', 1)
            ->whereNotNull('complex_unit_id')
            ->first();

        $membresia = $direccion ? ComplexUnitMembership::query()
            ->where('user_id', $direccion->user_id)
            ->where('complex_unit_id', $direccion->getAttribute('complex_unit_id'))
            ->whereNull('ended_at')
            ->first() : null;

        if (! $direccion || ! $membresia) {
            return null;
        }

        if ($membresia->confirmation_status === $estado) {
            return $membresia;
        }

        $membresia->update(['confirmation_status' => $estado, 'reviewed_by' => $quienDecide, 'reviewed_at' => now()]);
        $this->avisar($direccion, $estado);

        return $membresia;
    }

    private function avisar(UserAddress $d, string $estado): void
    {
        $conjunto = (string) (DB::table('residential_complexes')->where('id', $d->complex_id)->value('name') ?? 'tu conjunto');
        $puerta = "torre {$d->tower}, apto {$d->apartment}";

        $mensaje = $estado === ComplexUnitMembership::CONFIRMADA
            ? "La administración de {$conjunto} confirmó que vives en la {$puerta}. Ya puedes autorizar visitas."
            : "La administración de {$conjunto} no confirmó que vivas en la {$puerta}. Si es un error, habla con ellos.";

        Avisos::para(
            $d->user_id,
            $estado === ComplexUnitMembership::CONFIRMADA ? 'residencia_confirmada' : 'residencia_rechazada',
            $mensaje,
            ['address_id' => $d->address_id, 'complex_id' => $d->complex_id],
        );
    }
}
