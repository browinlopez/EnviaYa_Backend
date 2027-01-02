<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\StoreCreditMovement;
use App\Queries\VentasDelNegocio;
use App\Services\Devoluciones\CuentaDeLaDevolucion;
use App\Services\Ventas\ArqueoDeCaja;
use App\Services\Ventas\VentasEsperandoElPago;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

// Conteo a ciegas: lo esperado es el «debes tener» del Cierre, no lo que diga el tendero.
class CuadreDeCaja
{
    public const CAJA_SIGUE_ABIERTA = 'La caja del Mostrador sigue abierta: hay ventas esperando el pago.';

    public function __construct(private readonly ArqueoDeCaja $arqueo) {}

    /** @return array<string, mixed> */
    public function contar(int $negocio, int $quien, float $contado, ?string $nota): array
    {
        $hoy = now()->startOfDay();
        $esperado = round((float) app(CierreDelDia::class)->de($negocio, $hoy)['caja']['debes_tener'], 2);
        $contado = round($contado, 2);
        $nota = trim((string) $nota) === '' ? null : trim((string) $nota);

        if ($contado !== $esperado && $nota === null) {
            throw ValidationException::withMessages([
                'nota' => $contado < $esperado
                    ? 'Te faltan $'.number_format($esperado - $contado, 0, ',', '.').'. Escribe por qué.'
                    : 'Te sobran $'.number_format($contado - $esperado, 0, ',', '.').'. Escribe por qué.',
            ]);
        }

        $id = (int) DB::table('cash_day_counts')->insertGetId([
            'business_id' => $negocio,
            'day' => $hoy->toDateString(),
            'expected_amount' => $esperado,
            'counted_amount' => $contado,
            'notes' => $nota,
            'counted_by' => $quien,
            // La misma hora que las ventas y abonos (los pone la app): así se sabe qué entró después.
            'created_at' => now(),
        ]);

        return $this->conteos($negocio, $hoy)[0] + ['id' => $id] + $this->cerrarLaCaja($negocio, $quien, $contado - $esperado, $nota);
    }

    // El cuadre ya quedó: si el turno del Mostrador no cierra, se dice y no se pierde lo contado.
    /** @return array{caja_cerrada: bool, caja_aviso?: string} */
    private function cerrarLaCaja(int $negocio, int $quien, float $diferencia, ?string $nota): array
    {
        $esperado = $this->arqueo->esperadoDelTurno($negocio);

        if ($esperado === null) {
            return ['caja_cerrada' => false];
        }

        try {
            // Lo del turno más lo que sobró o faltó en el cuadre: el descuadre queda también en la caja.
            $this->arqueo->cerrar($negocio, $quien, max(0.0, round($esperado + $diferencia, 2)), $nota ?? 'Cerrada con el cuadre del día.');
        } catch (VentasEsperandoElPago) {
            return ['caja_cerrada' => false, 'caja_aviso' => self::CAJA_SIGUE_ABIERTA];
        } catch (RuntimeException) {
            // Otra venta la cerró o la abrió entretanto: el cuadre vale igual.
            return ['caja_cerrada' => false];
        }

        return ['caja_cerrada' => true];
    }

    // Después del conteo entró plata (venta, abono, devolución) o cambió lo esperado en la caja.
    /** @param array<string, mixed> $conteo */
    public function vencido(int $negocio, array $conteo, ?float $debesTener, CarbonInterface $hasta): bool
    {
        // Sin el «debes tener» (el inicio no arma el Cierre entero) se miran solo los movimientos.
        if ($debesTener !== null && round($debesTener, 2) !== round((float) $conteo['esperado'], 2)) {
            return true;
        }

        $contado = DB::table('cash_day_counts')->where('id', (int) $conteo['id'])->value('created_at');
        $despues = fn (string $columna) => fn ($q) => $q->where($columna, '>', $contado)->where($columna, '<=', $hasta);

        // Lo fiado no es plata que entra: se vende, pero el cliente lo paga después.
        $venta = VentasDelNegocio::sinFiado(DB::table('sales')->where('sales.business_id', $negocio)
            ->where('sales.status', 'completed')->where($despues('sales.completed_at')))->exists();
        $abono = DB::table('store_credit_movements as m')->join('store_credits as c', 'c.id', '=', 'm.store_credit_id')
            ->where('c.business_id', $negocio)->where('m.type', StoreCreditMovement::ABONO)
            ->where($despues('m.created_at'))->exists();
        $devolucion = DB::table('returns')->where('business_id', $negocio)
            ->whereIn('status', CuentaDeLaDevolucion::HECHAS)->where($despues('created_at'))->exists();

        return $venta || $abono || $devolucion;
    }

    // El último primero: el primero de la lista es el que vale.
    /** @return list<array<string, mixed>> */
    public function conteos(int $negocio, CarbonInterface $dia): array
    {
        return DB::table('cash_day_counts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.counted_by')
            ->where('c.business_id', $negocio)->where('c.day', $dia->toDateString())
            ->orderByDesc('c.id')
            ->get(['c.id', 'c.expected_amount', 'c.counted_amount', 'c.notes', 'c.created_at', 'u.name'])
            ->map(fn ($c) => [
                'id' => (int) $c->id,
                'esperado' => round((float) $c->expected_amount, 2),
                'contado' => round((float) $c->counted_amount, 2),
                'diferencia' => round((float) $c->counted_amount - (float) $c->expected_amount, 2),
                'nota' => $c->notes,
                'quien' => $c->name,
                'at' => $c->created_at,
            ])->values()->all();
    }

    // Para el Administrador: el último conteo de cada día y cuántas veces se contó.
    /** @return list<array<string, mixed>> */
    public function delPeriodo(int $negocio, CarbonInterface $desde, CarbonInterface $hasta): array
    {
        $filas = DB::table('cash_day_counts as c')
            ->leftJoin('users as u', 'u.id', '=', 'c.counted_by')
            ->where('c.business_id', $negocio)
            ->whereBetween('c.day', [$desde->toDateString(), $hasta->toDateString()])
            ->orderByDesc('c.day')->orderByDesc('c.id')
            ->get(['c.day', 'c.expected_amount', 'c.counted_amount', 'c.notes', 'c.created_at', 'u.name']);

        return $filas->groupBy('day')->map(fn ($del) => [
            'fecha' => (string) $del->first()->day,
            'esperado' => round((float) $del->first()->expected_amount, 2),
            'contado' => round((float) $del->first()->counted_amount, 2),
            'diferencia' => round((float) $del->first()->counted_amount - (float) $del->first()->expected_amount, 2),
            'nota' => $del->first()->notes,
            'quien' => $del->first()->name,
            'at' => $del->first()->created_at,
            'veces' => $del->count(),
        ])->values()->all();
    }
}
