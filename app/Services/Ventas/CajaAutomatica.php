<?php

declare(strict_types=1);

namespace App\Services\Ventas;

use App\Services\CobrosVencidos;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-005 §2: caja «Principal» por tienda; el turno se abre solo con la primera venta del día.
class CajaAutomatica
{
    public const CODIGO = 'principal';

    public const NOTA_SIN_ARQUEO = 'Cierre automático al abrir el turno de otro día: sin arqueo.';

    public function __construct(private readonly CobrosVencidos $vencidos) {}

    public function caja(int $negocioId): int
    {
        DB::table('cash_registers')->insertOrIgnore([
            'business_id' => $negocioId,
            'code' => self::CODIGO,
            'name' => 'Principal',
        ]);

        return (int) DB::table('cash_registers')->where('business_id', $negocioId)->where('code', self::CODIGO)->value('id');
    }

    // El turno de hoy; si quedó abierto el de otro día, se cierra sin arqueo y se abre uno nuevo.
    public function turno(int $negocioId, int $quien): int
    {
        $caja = $this->caja($negocioId);
        $zona = (string) (DB::table('businesses')->where('id', $negocioId)->value('timezone') ?: config('app.timezone'));
        $hoy = now()->setTimezone($zona)->toDateString();

        $abierto = DB::table('cash_register_sessions')->where('cash_register_id', $caja)->whereNull('closed_at')
            ->lockForUpdate()->first();

        if ($abierto !== null && now()->parse($abierto->opened_at)->setTimezone($zona)->toDateString() === $hoy) {
            return (int) $abierto->id;
        }

        if ($abierto !== null) {
            // Un QR de ayer esperando el pago no deja cerrar el turno: Bold dice si se cobra o se cancela.
            $this->vencidos->resolverTurno((int) $abierto->id);

            if (! $this->cerrarSinArqueo((int) $abierto->id, $quien)) {
                return (int) $abierto->id;
            }
        }

        try {
            return DB::transaction(fn () => (int) DB::table('cash_register_sessions')->insertGetId([
                'cash_register_id' => $caja,
                'business_id' => $negocioId,
                'opened_by' => $quien,
                'opening_amount' => 0,
                'opened_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Otra venta abrió el turno al mismo tiempo: se usa ese.
            return (int) DB::table('cash_register_sessions')->where('cash_register_id', $caja)->whereNull('closed_at')
                ->value('id');
        }
    }

    // Sin arqueo del dueño (ADR-009 §3) se cierra con lo esperado y queda anotado que no se contó.
    private function cerrarSinArqueo(int $turno, int $quien): bool
    {
        $esperado = (float) DB::table('cash_register_sessions')->where('id', $turno)->value('opening_amount')
            + (float) DB::table('cash_register_movements')->where('cash_register_session_id', $turno)->sum('amount_delta');

        try {
            DB::transaction(function () use ($turno, $quien, $esperado) {
                DB::table('cash_register_closures')->insert([
                    'cash_register_session_id' => $turno,
                    'expected_amount' => $esperado,
                    'counted_amount' => max(0, $esperado),
                    'notes' => self::NOTA_SIN_ARQUEO,
                ]);

                DB::table('cash_register_sessions')->where('id', $turno)->update(['closed_at' => now(), 'closed_by' => $quien]);
            });
        } catch (QueryException $e) {
            // Si Bold no resolvió el QR se vende en el turno de ayer en vez de fallar; el barrido lo cierra.
            if ($e->getCode() !== '23514') {
                throw $e;
            }

            Log::warning('El turno de otro día sigue abierto: tiene una venta esperando el pago', ['turno' => $turno]);

            return false;
        }

        return true;
    }
}
