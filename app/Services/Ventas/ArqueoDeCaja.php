<?php

declare(strict_types=1);

namespace App\Services\Ventas;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// ADR-009 §3: el dueño cuenta y cierra; si no lo hace, el turno se cierra solo al día siguiente.
class ArqueoDeCaja
{
    /** @return array<string, mixed> */
    public function estado(int $negocioId): array
    {
        $caja = DB::table('cash_registers')->where('business_id', $negocioId)->where('code', CajaAutomatica::CODIGO)->value('id');
        $abierto = $caja === null ? null : DB::table('v_cash_session_balances')->where('cash_register_id', $caja)
            ->whereNull('closed_at')->first();
        $cierre = $caja === null ? null : DB::table('v_cash_session_balances as b')
            ->join('cash_register_closures as c', 'c.cash_register_session_id', '=', 'b.session_id')
            ->where('b.cash_register_id', $caja)->whereNotNull('b.closed_at')->orderByDesc('b.closed_at')
            ->first(['b.session_id', 'b.closed_at', 'c.expected_amount', 'c.counted_amount', 'c.notes']);

        return [
            'abierta' => $abierto !== null,
            'turno_id' => $abierto === null ? null : (int) $abierto->session_id,
            'abierta_at' => $abierto?->opened_at,
            'base' => $abierto === null ? 0.0 : round((float) DB::table('cash_register_sessions')
                ->where('id', $abierto->session_id)->value('opening_amount'), 2),
            'efectivo_esperado' => $abierto === null ? 0.0 : round((float) $abierto->expected_amount, 2),
            'ventas_en_efectivo' => $abierto === null ? 0 : DB::table('cash_register_movements')
                ->where('cash_register_session_id', $abierto->session_id)->where('movement_type', 'sale')->count(),
            'ultimo_cierre' => $cierre === null ? null : [
                'turno_id' => (int) $cierre->session_id,
                'cerrada_at' => $cierre->closed_at,
                'esperado' => round((float) $cierre->expected_amount, 2),
                'contado' => round((float) $cierre->counted_amount, 2),
                'diferencia' => round((float) $cierre->counted_amount - (float) $cierre->expected_amount, 2),
                'contada' => $cierre->notes !== CajaAutomatica::NOTA_SIN_ARQUEO,
            ],
        ];
    }

    // Lo que debería haber en el turno abierto (base más movimientos); null si no hay turno.
    public function esperadoDelTurno(int $negocioId): ?float
    {
        $turno = DB::table('cash_register_sessions as s')
            ->join('cash_registers as r', 'r.id', '=', 's.cash_register_id')
            ->where('s.business_id', $negocioId)->where('r.code', CajaAutomatica::CODIGO)->whereNull('s.closed_at')
            ->first(['s.id', 's.opening_amount']);

        return $turno === null ? null : round((float) $turno->opening_amount
            + (float) DB::table('cash_register_movements')->where('cash_register_session_id', $turno->id)->sum('amount_delta'), 2);
    }

    /** @return array{turno_id: int, esperado: float, contado: float, diferencia: float} */
    public function cerrar(int $negocioId, int $quien, float $contado, ?string $notas): array
    {
        return DB::transaction(function () use ($negocioId, $quien, $contado, $notas) {
            // El turno bloqueado: una venta en efectivo a la vez cambiaría lo esperado debajo del conteo.
            $turno = DB::table('cash_register_sessions as s')
                ->join('cash_registers as r', 'r.id', '=', 's.cash_register_id')
                ->where('s.business_id', $negocioId)->where('r.code', CajaAutomatica::CODIGO)->whereNull('s.closed_at')
                ->lockForUpdate()->first(['s.id', 's.opening_amount']);

            if ($turno === null) {
                throw new RuntimeException('No hay caja abierta: se abre sola con la primera venta de mostrador.');
            }

            $esperado = round((float) $turno->opening_amount
                + (float) DB::table('cash_register_movements')->where('cash_register_session_id', $turno->id)->sum('amount_delta'), 2);

            try {
                DB::table('cash_register_closures')->insert([
                    'cash_register_session_id' => $turno->id,
                    'expected_amount' => $esperado,
                    'counted_amount' => round($contado, 2),
                    'notes' => $notas,
                ]);
                DB::table('cash_register_sessions')->where('id', $turno->id)->update(['closed_at' => now(), 'closed_by' => $quien]);
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'Resolve open POS sales')) {
                    throw new VentasEsperandoElPago;
                }
                throw $e;
            }

            return [
                'turno_id' => (int) $turno->id,
                'esperado' => $esperado,
                'contado' => round($contado, 2),
                'diferencia' => round($contado - $esperado, 2),
            ];
        });
    }
}
