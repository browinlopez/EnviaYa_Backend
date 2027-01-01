<?php

declare(strict_types=1);

namespace App\Queries;

use App\Services\CreditoDeTienda;
use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\Identidad\RolesDelUsuario;
use Illuminate\Support\Facades\DB;

// Lo que le debe el equipo a la tienda (ADR-011), con los que ya salieron y todavía deben.
class DeudaDelEquipo
{
    public function __construct(private readonly CreditoDeTienda $creditos, private readonly RolesDelUsuario $roles) {}

    /** @return array{total: float, personas: list<array<string, mixed>>} */
    public function de(int $negocioId): array
    {
        $equipo = $this->equipo($negocioId);
        $cupos = $this->creditos->cuposDe($negocioId, array_keys($equipo));
        $nombres = DB::table('users')->whereIn('id', array_keys($equipo))->get(['id', 'name', 'phone'])->keyBy('id');
        $sinCupo = ['limite' => 0.0, 'usado' => 0.0, 'disponible' => 0.0];

        $personas = [];
        foreach ($equipo as $userId => $vinculo) {
            $cupo = $cupos[$userId] ?? $sinCupo;
            // Quien salió sale solo si todavía debe: sin deuda ya no es asunto de la tienda.
            if (! $vinculo['sigue'] && $cupo['usado'] <= 0) {
                continue;
            }
            $persona = $nombres->get($userId);
            $personas[] = [
                'user_id' => $userId,
                'name' => $persona?->name,
                'phone' => $persona?->phone,
                'rol' => $vinculo['rol'],
                'sigue_en_equipo' => $vinculo['sigue'],
                'domiciliario_id' => $vinculo['domiciliario_id'],
                'debe' => $cupo['usado'],
                'limite' => $cupo['limite'],
                'disponible' => $cupo['disponible'],
            ];
        }

        usort($personas, fn (array $a, array $b) => [$b['debe'], (string) $a['name'], $a['user_id']]
            <=> [$a['debe'], (string) $b['name'], $b['user_id']]);

        return ['total' => round(array_sum(array_column($personas, 'debe')), 2), 'personas' => $personas];
    }

    /** @return array<int, array{rol: string, sigue: bool, domiciliario_id: ?int}> */
    private function equipo(int $negocioId): array
    {
        $equipo = [];

        $domiciliarios = DB::table('business_couriers as bc')->join('couriers as c', 'c.id', '=', 'bc.courier_id')
            ->where('bc.business_id', $negocioId)->orderBy('bc.status')->get(['c.user_id', 'bc.courier_id', 'bc.status']);
        foreach ($domiciliarios as $d) {
            $equipo[(int) $d->user_id] = ['rol' => EmpleadoComoCliente::DOMICILIARIO,
                'sigue' => (int) $d->status === 1, 'domiciliario_id' => (int) $d->courier_id];
        }

        // Quien administra y también reparte se muestra como administrador, igual que en `mi-tienda`.
        $administradores = DB::table('business_memberships')->where('business_id', $negocioId)
            ->where('role_id', $this->roles->idDelRol('business', 'manager'))->get(['user_id', 'is_active']);
        foreach ($administradores as $a) {
            $antes = $equipo[(int) $a->user_id] ?? ['rol' => '', 'sigue' => false, 'domiciliario_id' => null];
            if ($antes['sigue'] && ! $a->is_active) {
                continue;
            }
            $equipo[(int) $a->user_id] = ['rol' => EmpleadoComoCliente::ADMINISTRADOR,
                'sigue' => (bool) $a->is_active || $antes['sigue'], 'domiciliario_id' => $antes['domiciliario_id']];
        }

        return $equipo;
    }
}
