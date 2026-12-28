<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentRefund;
use App\Support\Pesos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// La plata que la tienda le debe al cliente: no vence y se calcula sumando su libro.
class SaldoAFavor
{
    // El medio «Saldo a favor» (`customer_balance`): nunca se lista, lo pone el servidor.
    public const METODO = 9;

    // Con el saldo se completa efectivo contra entrega o fiado; la pasarela cobra el total del pedido.
    public const SE_COMBINA_CON = [1, 7];

    public const SIN_MEDIO = 'Tu saldo a favor no alcanza para todo el pedido: escoge cómo pagar lo que falta.';

    // Lo que pide el cuerpo: true es todo lo que alcance; un número, hasta ese monto; lo demás, nada.
    public static function tope(mixed $pedido): float
    {
        return match (true) {
            $pedido === true => PHP_FLOAT_MAX,
            is_numeric($pedido) => max(0.0, round((float) $pedido, 2)),
            default => 0.0,
        };
    }

    // Cuánto se aplicaría hoy, sin bloquear: la cotización y el chequeo antes de armar el pedido.
    public function aplicable(int $negocioId, int $userId, float $total, mixed $pedido): float
    {
        $tope = self::tope($pedido);

        return $tope <= 0 || $total <= 0 ? 0.0 : round(min($tope, $total, $this->saldo($negocioId, $userId)), 2);
    }

    // Antes de armar el pedido: no más del saldo, y combinado solo con efectivo o fiado.
    public function paraElPedido(int $negocioId, int $userId, float $total, mixed $pedido, int $metodo): float
    {
        $tope = self::tope($pedido);
        $saldo = $this->saldo($negocioId, $userId);

        if ($pedido !== true && $tope > $saldo + 0.005) {
            throw new RuntimeException(sprintf('Tu saldo a favor en esta tienda es %s: no puedes usar %s.', Pesos::texto($saldo), Pesos::texto($tope)));
        }

        $monto = $this->aplicable($negocioId, $userId, $total, $pedido);

        // Sin medio de pago, el saldo tiene que cubrir el pedido entero.
        if ($metodo === self::METODO && $monto < $total) {
            throw new RuntimeException(self::SIN_MEDIO);
        }

        if ($monto > 0 && $monto < $total && ! in_array($metodo, self::SE_COMBINA_CON, true)) {
            throw new RuntimeException('Tu saldo a favor no alcanza para todo el pedido: paga lo que falta en efectivo o con fiado.');
        }

        return $monto;
    }

    // Dentro de la transacción del pedido: la cuenta bloqueada impide que dos pedidos gasten lo mismo.
    public function usar(OrdersSales $venta, int $userId, float $monto): float
    {
        $cuenta = DB::table('customer_balances')->where('business_id', $venta->business_id)->where('user_id', $userId)
            ->lockForUpdate()->value('id');
        $saldo = $cuenta === null ? 0.0 : round((float) DB::table('customer_balance_movements')
            ->where('customer_balance_id', $cuenta)->sum('amount'), 2);
        $monto = round(min($monto, (float) $venta->total), 2);

        if ($monto <= 0) {
            return 0.0;
        }

        if ($cuenta === null || $monto > $saldo + 0.005) {
            throw new RuntimeException(sprintf(
                'Tu saldo a favor en esta tienda es %s y no alcanza para usar %s. Revisa el total y vuelve a intentar.',
                Pesos::texto($saldo), Pesos::texto($monto),
            ));
        }

        $pago = Payment::create([
            'sale_id' => $venta->id, 'business_id' => $venta->business_id, 'payment_method_id' => self::METODO,
            'amount' => $monto, 'currency' => $venta->currency ?? 'COP', 'status' => 'succeeded', 'paid_at' => now(),
            'idempotency_key' => 'saldo:'.$venta->id,
        ]);
        DB::table('customer_balance_movements')->insert([
            'customer_balance_id' => $cuenta, 'type' => 'uso', 'amount' => -$monto, 'sale_id' => $venta->id,
            'payment_id' => $pago->id, 'event_key' => 'pedido:'.$venta->id, 'created_by' => $userId,
        ]);

        return $monto;
    }

    // Al cancelar o rechazar: el pago con saldo se devuelve entero y el saldo vuelve. Idempotente.
    public function reversarUso(OrdersSales $venta, ?int $porQuien, string $motivo): float
    {
        $uso = DB::table('customer_balance_movements')->where('sale_id', $venta->id)->where('type', 'uso')->first();

        if ($uso === null || DB::table('customer_balance_movements')->where('reverses_id', $uso->id)->exists()) {
            return 0.0;
        }

        $monto = round(-(float) $uso->amount, 2);
        $devolucion = PaymentRefund::create([
            'payment_id' => $uso->payment_id, 'amount' => $monto, 'status' => 'succeeded',
            'provider_refund_id' => RegistroDeLaDevolucion::POR_SALDO.'cancelacion:'.$venta->id,
            'idempotency_key' => 'cancelacion:'.$venta->id, 'reason' => mb_substr($motivo, 0, 500),
            'requested_by' => $porQuien, 'confirmed_at' => now(),
        ]);
        DB::table('customer_balance_movements')->insert([
            'customer_balance_id' => $uso->customer_balance_id, 'type' => 'reverso', 'amount' => $monto,
            'sale_id' => $venta->id, 'reverses_id' => $uso->id, 'refund_id' => $devolucion->id,
            'event_key' => 'cancelacion:'.$venta->id, 'notes' => mb_substr($motivo, 0, 300), 'created_by' => $porQuien,
        ]);

        return $monto;
    }

    // Bold cobra el total del pedido: con parte pagada con saldo, lo que falta va en efectivo.
    public const SOLO_EFECTIVO = 'Este pedido se pagó en parte con saldo a favor: lo que falta se cobra en efectivo.';

    public static function pagoEnParte(int $ventaId): bool
    {
        return DB::table('payments')->where('sale_id', $ventaId)->where('payment_method_id', self::METODO)
            ->where('status', 'succeeded')->exists();
    }

    public static function devueltoAlCancelar(int $ventaId): float
    {
        return round((float) DB::table('customer_balance_movements')->where('sale_id', $ventaId)->where('type', 'reverso')
            ->sum('amount'), 2);
    }

    // Lo pagado con saldo en cada venta, en SQL: el corte y el Cierre del día lo leen así.
    public static function pagadoSql(string $venta): string
    {
        return "COALESCE((SELECT SUM(ps.amount) FROM payments ps WHERE ps.sale_id = {$venta} AND ps.status = 'succeeded'"
            .' AND ps.payment_method_id = '.self::METODO.'), 0)';
    }

    // El saldo de cada cliente de la tienda en una sola consulta: la lista no pregunta uno por uno.
    /** @return array<int, float> */
    public function deLaTienda(int $negocioId): array
    {
        return DB::table('v_customer_balances')->where('business_id', $negocioId)->where('balance', '>', 0)
            ->pluck('balance', 'user_id')->map(fn ($b) => round((float) $b, 2))->all();
    }

    public function saldo(int $negocioId, int $userId): float
    {
        return round((float) DB::table('v_customer_balances')->where('business_id', $negocioId)
            ->where('user_id', $userId)->value('balance'), 2);
    }

    /** @return array<int, float> saldo por usuario, solo de quien tiene cuenta en la tienda */
    public function deVarios(int $negocioId, array $userIds): array
    {
        return DB::table('v_customer_balances')->where('business_id', $negocioId)->whereIn('user_id', $userIds)
            ->pluck('balance', 'user_id')->map(fn ($v) => round((float) $v, 2))->all();
    }

    /** @return list<array{busines_id: int, tienda: string|null, saldo: float}> */
    public function delCliente(int $userId): array
    {
        return DB::table('v_customer_balances as v')->join('businesses as b', 'b.id', '=', 'v.business_id')
            ->where('v.user_id', $userId)->orderBy('b.name')
            ->get(['v.business_id', 'b.name', 'v.balance'])
            ->map(fn ($f) => ['busines_id' => (int) $f->business_id, 'tienda' => $f->name, 'saldo' => round((float) $f->balance, 2)])
            ->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function movimientos(int $negocioId, int $userId, int $limite = 100): array
    {
        return DB::table('customer_balance_movements as m')
            ->join('customer_balances as b', 'b.id', '=', 'm.customer_balance_id')
            ->where('b.business_id', $negocioId)->where('b.user_id', $userId)
            ->orderByDesc('m.id')->limit($limite)
            ->get(['m.id', 'm.type', 'm.amount', 'm.return_id', 'm.sale_id', 'm.notes', 'm.created_at',
                DB::raw('(SELECT r.sale_id FROM returns r WHERE r.id = m.return_id) as devuelto_de')])
            ->map(fn ($m) => [
                'id' => (int) $m->id,
                'tipo' => (string) $m->type,
                'valor' => round((float) $m->amount, 2),
                'devolucion_id' => $m->return_id !== null ? (int) $m->return_id : null,
                // De qué pedido salió el abono o en cuál se usó.
                'order_id' => $m->sale_id !== null ? (int) $m->sale_id : ($m->devuelto_de !== null ? (int) $m->devuelto_de : null),
                'nota' => $m->notes,
                'fecha' => $m->created_at !== null ? Carbon::parse($m->created_at)->toIso8601String() : null,
            ])->values()->all();
    }

    // Dentro de la transacción de la devolución: la cuenta nace con el primer abono.
    public function abonar(int $negocioId, int $userId, float $monto, int $devolucionId, int $refundId, ?int $porQuien): int
    {
        DB::table('customer_balances')->insertOrIgnore(['business_id' => $negocioId, 'user_id' => $userId]);
        $cuenta = (int) DB::table('customer_balances')->where('business_id', $negocioId)->where('user_id', $userId)->value('id');

        return (int) DB::table('customer_balance_movements')->insertGetId([
            'customer_balance_id' => $cuenta,
            'type' => 'abono',
            'amount' => round($monto, 2),
            'return_id' => $devolucionId,
            'refund_id' => $refundId,
            'event_key' => 'devolucion:'.$refundId,
            'created_by' => $porQuien,
        ]);
    }
}
