<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Conjunto\ComplexStaff;
use App\Models\Conjunto\ComplexUnitMembership;
use App\Models\Notification;
use App\Models\User\UserAddress;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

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

    // Para la central, con contacto: confirma en los conjuntos sin administrador.
    /** @return Collection<int, \stdClass> */
    public function delConjunto(int $complexId, ?string $estado = null): Collection
    {
        return DB::table('v_complex_active_residents as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->leftJoin('complex_unit_memberships as m', function ($j) {
                $j->on('m.complex_unit_id', '=', 'r.complex_unit_id')->on('m.user_id', '=', 'r.user_id')
                    ->whereNull('m.ended_at');
            })
            ->leftJoin('users as rev', 'rev.id', '=', 'm.reviewed_by')
            ->where('r.complex_id', $complexId)
            ->when($estado, fn ($q) => $q->where('r.confirmation_status', $estado))
            // Lo que espera, primero: es lo que hay que resolver.
            ->orderByRaw("CASE r.confirmation_status WHEN 'pending' THEN 0 ELSE 1 END")
            ->orderByRaw('LENGTH(r.tower_code), r.tower_code, LENGTH(r.unit_code), r.unit_code')
            ->limit(self::TOPE)
            ->selectRaw('(SELECT MAX(a.id) FROM user_addresses a WHERE a.user_id = r.user_id'
                .' AND a.complex_unit_id = r.complex_unit_id AND a.status = 1) as address_id')
            ->addSelect([
                'r.user_id', 'u.name', 'u.email', 'u.phone', 'r.tower_code as tower', 'r.unit_code as apartment',
                'r.confirmation_status', 'r.started_at', 'm.reviewed_at', 'rev.name as reviewed_by_name',
            ])
            ->get()
            ->map(function ($f) {
                $f->address_id = $f->address_id === null ? null : (int) $f->address_id;
                $f->user_id = (int) $f->user_id;
                $f->residency_state = ComplexUnitMembership::EN_LA_API[$f->confirmation_status] ?? null;
                unset($f->confirmation_status);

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

    // Una residencia abierta por apartamento: el aviso sale una vez, cuando nace pendiente.
    public function avisarQueEspera(int $membresiaId): void
    {
        try {
            $m = ComplexUnitMembership::with('unit.tower')->find($membresiaId);
            // Si ya la decidieron o se cerró antes del commit, no hay nada que pedir.
            if (! $m || $m->ended_at || $m->confirmation_status !== ComplexUnitMembership::PENDIENTE || ! $m->unit) {
                return;
            }

            $complexId = (int) $m->unit->complex_id;
            $addressId = (int) DB::table('user_addresses')->where('user_id', $m->user_id)
                ->where('complex_unit_id', $m->complex_unit_id)->where('status', 1)->max('id');
            $nombre = (string) (DB::table('users')->where('id', $m->user_id)->value('name') ?? 'Un vecino');
            $mensaje = "{$nombre} dice que vive en la torre {$m->unit->tower?->code}, apto {$m->unit->unit_code}."
                .' Confírmalo o recházalo en Residentes.';

            $administradores = ComplexStaff::where('complex_id', $complexId)
                ->where('role', ComplexStaff::DUENO)->where('is_active', true)->with('user')->get()
                ->map(fn (ComplexStaff $f) => $f->user)
                ->filter(fn ($u) => $u && $u->state && (int) $u->rol === ComplexStaff::ROL_DUENO);

            foreach ($administradores as $admin) {
                $avisado = Notification::where('user_id', $admin->getKey())
                    ->where('type', 'residente_por_confirmar')
                    ->where('data->membership_id', (string) $membresiaId)
                    ->exists();
                if (! $avisado) {
                    Avisos::para((int) $admin->getKey(), 'residente_por_confirmar', $mensaje, [
                        'address_id' => $addressId,
                        'membership_id' => $membresiaId,
                        'complex_id' => $complexId,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            // Guardar la dirección no puede caerse por no poder avisar al administrador.
            Log::warning('No se pudo avisar al administrador del conjunto', [
                'membership_id' => $membresiaId,
                'error' => $e->getMessage(),
            ]);
        }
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
