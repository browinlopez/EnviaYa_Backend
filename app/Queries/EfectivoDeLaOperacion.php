<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\CashDeposit;
use App\Support\PeriodoDelListado;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * LAS LECTURAS DEL EFECTIVO DE LA OPERACIÓN.
 *
 * §12 pide las consultas complejas en `Queries/`. Esto eran dos consultas con
 * cuatro uniones, un `GROUP BY`, un `HAVING` crudo y un orden por agregado,
 * dentro de `Operacion\EfectivoController`.
 *
 * RECIBE LOS FILTROS, NO LA PETICIÓN, igual que las demás.
 */
class EfectivoDeLaOperacion
{
    /**
     * Los depósitos declarados, con el nombre de quien los declaró.
     *
     * El tope de 200 va aquí y no en el controlador porque es parte de la
     * consulta: sin él, la pantalla descarga la tabla entera el día que
     * crezca.
     *
     * @return Collection<int, CashDeposit>
     */
    /** @param  array{desde: ?string, hasta: ?string}|null  $periodo  Fecha de la entrega del efectivo. */
    public function depositos(?string $estado = null, ?int $domiciliario = null, ?array $periodo = null): Collection
    {
        $q = CashDeposit::query()
            ->leftJoin('couriers as d', 'd.id', '=', 'cash_deposits.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->select([
                'cash_deposits.*',
                'u.name as domiciliary_name',
            ]);

        if ($estado) {
            $q->where('cash_deposits.status', CashDeposit::estadoEnV3($estado));
        }

        if ($domiciliario) {
            $q->where('cash_deposits.courier_id', $domiciliario);
        }

        PeriodoDelListado::aplicar($q, $periodo, 'cash_deposits.deposited_at');

        // Sin periodo, los 200 más recientes; con periodo se acota por fechas y el tope sube.
        return $q->latest('cash_deposits.created_at')->limit($periodo ? 5000 : 200)->get();
    }

    // Quién debe cuánto ahora mismo, de la vista de saldos; los que están en cero no salen.
    /** @return Collection<int, stdClass> */
    public function saldos(?int $negocio = null): Collection
    {
        return DB::table('v_courier_cash_balances as s')
            ->join('couriers as d', 'd.id', '=', 's.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->where('s.balance', '<>', 0)
            // El saldo sigue siendo la bolsa completa: es una sola para todas las tiendas, no se desglosa.
            ->when($negocio, fn ($q) => $q->whereExists(fn ($sub) => $sub
                ->from('business_couriers as bc')
                ->whereColumn('bc.courier_id', 's.courier_id')
                ->where('bc.business_id', $negocio)
                ->where('bc.status', 1)))
            ->orderByDesc('s.balance')
            ->get(['s.courier_id as domiciliary_id', 'u.name', 's.balance']);
    }
}
