<?php

declare(strict_types=1);

namespace App\Queries;

use App\Models\Operacion\StoreCreditMovement;
use App\Services\CreditoDeTienda;
use App\Services\Equipo\EmpleadoComoCliente;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

// La ficha «Como cliente» del empleado (ADR-011): compras, cupo, deuda y abonos en esta tienda.
class EmpleadoComoClienteDeLaTienda
{
    private const COMPRAS = 50;

    private const MOVIMIENTOS = 100;

    public function __construct(private readonly CreditoDeTienda $creditos, private readonly EmpleadoComoCliente $empleados) {}

    /** @return array<string, mixed> */
    public function de(int $negocioId, int $userId): array
    {
        $persona = DB::table('users')->where('id', $userId)->first(['id', 'name', 'email', 'phone']);
        $afiliacion = DB::table('business_customers')->where('business_id', $negocioId)->where('user_id', $userId)->first(['is_employee']);
        $cupo = $this->creditos->cupo($negocioId, $userId);
        $movimientos = $this->movimientos($negocioId, $userId);

        return [
            'user_id' => $userId,
            'name' => $persona?->name,
            'email' => $persona?->email,
            'phone' => $persona?->phone,
            'rol' => $this->empleados->rolEn($userId, $negocioId),
            'es_empleado' => (bool) ($afiliacion->is_employee ?? false),
            'afiliado' => $afiliacion !== null,
            'cupo' => $cupo,
            'debe' => $cupo['usado'],
            'fiado' => $this->creditos->resumenDeLaTienda($negocioId),
            'compras' => $this->compras($negocioId, $userId),
            'abonos' => array_values(array_filter($movimientos, fn (array $m) => $m['tipo'] === 'abono')),
            'movimientos' => $movimientos,
        ];
    }

    /** @return list<array<string, mixed>> pedidos de la app y ventas de Mostrador a su nombre */
    private function compras(int $negocioId, int $userId): array
    {
        return DB::table('sales as s')
            ->join('buyers as b', 'b.id', '=', 's.buyer_id')
            ->where('b.user_id', $userId)->where('s.business_id', $negocioId)->where('s.status', '<>', 'draft')
            ->orderByDesc('s.id')->limit(self::COMPRAS)
            ->get(['s.id', 's.channel', 's.status', 's.total', 's.created_at', 's.is_employee_purchase',
                DB::raw('(SELECT min(p.payment_method_id) FROM payments p WHERE p.sale_id = s.id) as metodo')])
            ->map(fn ($s) => [
                'id' => (int) $s->id,
                'origen' => $s->channel === 'pos' ? 'mostrador' : 'app',
                'estado' => match ($s->status) {
                    'completed' => 'entregado',
                    'cancelled' => 'cancelado',
                    default => 'en_curso',
                },
                'total' => round((float) $s->total, 2),
                'fecha' => Carbon::parse($s->created_at)->toIso8601String(),
                'methods_id' => $s->metodo === null ? null : (int) $s->metodo,
                'fiado' => (int) $s->metodo === CreditoDeTienda::METODO,
                'pedido_de_empleado' => (bool) $s->is_employee_purchase,
            ])->all();
    }

    /** @return list<array<string, mixed>> el mismo renglón que `negocio/creditos/{id}/movimientos` */
    private function movimientos(int $negocioId, int $userId): array
    {
        return StoreCreditMovement::query()
            ->join('store_credits as c', 'c.id', '=', 'store_credit_movements.store_credit_id')
            ->where('c.business_id', $negocioId)->where('c.user_id', $userId)
            ->orderByDesc('store_credit_movements.id')->limit(self::MOVIMIENTOS)
            ->get(['store_credit_movements.id', 'store_credit_movements.type', 'store_credit_movements.amount',
                'store_credit_movements.sale_id', 'store_credit_movements.notes', 'store_credit_movements.paid_with',
                'store_credit_movements.created_at'])
            ->map(fn (StoreCreditMovement $m) => [
                'id' => (int) $m->id,
                'tipo' => $m->tipoDeAntes(),
                'valor' => (float) $m->amount,
                'order_id' => $m->sale_id === null ? null : (int) $m->sale_id,
                'nota' => $m->notes,
                'como_pago' => $m->paid_with,
                'fecha' => $m->created_at?->toIso8601String(),
            ])->values()->all();
    }
}
