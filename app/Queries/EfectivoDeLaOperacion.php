<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\CashDeposit;
use App\Support\ListadoPaginado;
use App\Support\RangoDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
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
    /** @param  array{0: Carbon, 1: Carbon}|null  $rango  días en que se entregó el efectivo */
    public function depositos(?string $estado = null, ?int $domiciliario = null, ?array $rango = null): Collection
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

        RangoDeFechas::recortar($q, $rango, 'cash_deposits.deposited_at');

        // Sin periodo, los 200 más recientes; con periodo se acota por fechas y el tope sube.
        return $q->latest('cash_deposits.created_at')->limit($rango ? 5000 : 200)->get();
    }

    // Para cuadrar contra el extracto: el día de la consignación, no el de la confirmación.
    private const FECHA = 'COALESCE(cash_deposits.deposited_at, cash_deposits.created_at)';

    /** @param array{0: Carbon, 1: Carbon}|null $rango */
    public function consignaciones(?string $estado, ?int $domiciliario, ?array $rango, ?string $canal): Builder
    {
        $estados = collect(CashDeposit::ESTADOS_DE_ANTES)->map(fn ($es, $v3) => "WHEN '{$v3}' THEN '{$es}'")->implode(' ');
        $canales = collect(CashDeposit::CANALES_DE_ANTES)->map(fn ($es, $v3) => "WHEN '{$v3}' THEN '{$es}'")->implode(' ');

        return DB::table('cash_deposits')
            ->leftJoin('couriers as d', 'd.id', '=', 'cash_deposits.courier_id')
            ->leftJoin('users as u', 'u.id', '=', 'd.user_id')
            ->leftJoin('businesses as b', 'b.id', '=', 'cash_deposits.business_id')
            ->leftJoin('users as cu', 'cu.id', '=', 'cash_deposits.confirmed_by')
            ->when($estado, fn ($q) => $q->where('cash_deposits.status', CashDeposit::estadoEnV3((string) $estado)))
            ->when($domiciliario, fn ($q) => $q->where('cash_deposits.courier_id', $domiciliario))
            ->when($canal, fn ($q) => $q->where('cash_deposits.channel', array_flip(CashDeposit::CANALES_DE_ANTES)[$canal] ?? $canal))
            ->when($rango, fn ($q) => $q->whereRaw(self::FECHA.' >= ?', [$rango[0]])
                ->whereRaw(self::FECHA.' < ?', [$rango[1]->copy()->addDay()->startOfDay()]))
            ->select(['cash_deposits.id', 'cash_deposits.courier_id as domiciliary_id', 'u.name as domiciliary_name',
                'b.name as business_name', 'cash_deposits.amount', 'cash_deposits.reference', 'cash_deposits.deposited_at',
                'cash_deposits.created_at', 'cash_deposits.confirmed_at', 'cu.name as confirmed_by_name', 'cash_deposits.notes'])
            ->selectRaw(self::FECHA.' as fecha')
            ->selectRaw("(CASE cash_deposits.status {$estados} END) as state")
            ->selectRaw("(CASE cash_deposits.channel {$canales} END) as canal");
    }

    /** @return array<string, float|int> */
    public function resumenDeConsignaciones(Builder $filtrada): array
    {
        $r = ListadoPaginado::soloAgregados($filtrada, 'COUNT(*) AS n, COALESCE(SUM(cash_deposits.amount), 0) AS total,'
            ." COALESCE(SUM(cash_deposits.amount) FILTER (WHERE cash_deposits.status = 'confirmed'), 0) AS confirmado,"
            ." COUNT(*) FILTER (WHERE cash_deposits.status = 'confirmed') AS confirmadas,"
            ." COALESCE(SUM(cash_deposits.amount) FILTER (WHERE cash_deposits.status = 'pending'), 0) AS pendiente,"
            ." COUNT(*) FILTER (WHERE cash_deposits.status = 'pending') AS pendientes");

        return ['n' => (int) ($r->n ?? 0), 'total' => round((float) ($r->total ?? 0), 2),
            'confirmado' => round((float) ($r->confirmado ?? 0), 2), 'confirmadas' => (int) ($r->confirmadas ?? 0),
            'pendiente' => round((float) ($r->pendiente ?? 0), 2), 'pendientes' => (int) ($r->pendientes ?? 0)];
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
