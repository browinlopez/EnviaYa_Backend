<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\NoSeFia;
use App\Models\Business;
use App\Models\Business\BusinessUserAffiliation;
use App\Models\Operacion\Settlement;
use App\Models\Operacion\StoreCredit;
use App\Models\Operacion\StoreCreditMovement;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentRefund;
use App\Services\Equipo\EmpleadoComoCliente;
use App\Services\Negocios\ModulosDeLaTienda;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;

// El fiado (ADR-006 §4): el saldo sale de `v_store_credit_balances` y el cupo lo cuida el trigger.
class CreditoDeTienda
{
    public const METODO = 7;

    public function estaAfiliado(int $negocioId, int $userId): bool
    {
        return BusinessUserAffiliation::where('business_id', $negocioId)->where('user_id', $userId)->exists();
    }

    public function usado(int $creditoId): float
    {
        return round((float) DB::table('v_store_credit_balances')->where('store_credit_id', $creditoId)->value('balance'), 2);
    }

    /** @return array{limite: float, usado: float, disponible: float} */
    public function cupo(int $negocioId, int $userId): array
    {
        return self::comoCupo(DB::table('v_store_credit_balances')->where('business_id', $negocioId)->where('user_id', $userId)->first());
    }

    /**
     * El cupo de cada cliente de la tienda en una consulta; quien no tiene cupo no sale (vale cero).
     *
     * @param  list<int>  $userIds
     * @return array<int, array{limite: float, usado: float, disponible: float}>
     */
    public function cuposDe(int $negocioId, array $userIds): array
    {
        return $userIds === [] ? [] : DB::table('v_store_credit_balances')->where('business_id', $negocioId)
            ->whereIn('user_id', $userIds)->get()
            ->mapWithKeys(fn ($f) => [(int) $f->user_id => self::comoCupo($f)])->all();
    }

    /** @return array{limite: float, usado: float, disponible: float} */
    private static function comoCupo(?object $saldo): array
    {
        if ($saldo === null) {
            return ['limite' => 0.0, 'usado' => 0.0, 'disponible' => 0.0];
        }

        // Bajar el cupo por debajo de lo usado es válido: queda en cero disponible, no en negativo.
        return [
            'limite' => (float) $saldo->credit_limit,
            'usado' => round((float) $saldo->balance, 2),
            'disponible' => max(0.0, round((float) $saldo->available, 2)),
        ];
    }

    // ADR-009 §4: el corte en rojo que ningún corte vivo arrastró todavía es deuda de la tienda.
    public function corteEnRojoPendiente(int $negocioId): ?Settlement
    {
        return Settlement::where('type', 'business')
            ->where('business_id', $negocioId)
            ->where('status', '!=', 'cancelled')
            ->where('net_payable', '<', 0)
            ->whereNotExists(fn ($q) => $q->from('settlements as s2')
                ->whereColumn('s2.carried_from_id', 'settlements.id')
                ->where('s2.status', '!=', 'cancelled')
                ->selectRaw('1'))
            ->orderByDesc('id')
            ->first();
    }

    public function deudaDeLaTienda(int $negocioId): float
    {
        $corte = $this->corteEnRojoPendiente($negocioId);

        return $corte ? round(-1 * (float) $corte->net_payable, 2) : 0.0;
    }

    public function asignadoPorLaTienda(int $negocioId, ?int $exceptoUserId = null): float
    {
        return round((float) StoreCredit::where('business_id', $negocioId)
            ->when($exceptoUserId, fn ($q) => $q->where('user_id', '!=', $exceptoUserId))
            ->sum('credit_limit'), 2);
    }

    /** @return array<string, mixed> */
    public function resumenDeLaTienda(int $negocioId): array
    {
        $tope = Business::whereKey($negocioId)->value('credit_debt_cap');
        $asignado = $this->asignadoPorLaTienda($negocioId);
        $deuda = $this->deudaDeLaTienda($negocioId);
        $usado = round((float) DB::table('v_store_credit_balances')->where('business_id', $negocioId)->sum('balance'), 2);

        return [
            'habilitado' => $tope !== null && (float) $tope > 0,
            'tope' => $tope === null ? null : (float) $tope,
            'asignado' => $asignado,
            'por_asignar' => $tope === null ? 0.0 : max(0.0, round((float) $tope - $asignado, 2)),
            'usado' => $usado,
            'deuda_arrastrada' => $deuda,
            'puede_vender' => $tope !== null && (float) $tope > 0 && $deuda < (float) $tope
                && ! ModulosDeLaTienda::apagado($negocioId, 'creditos'),
        ];
    }

    // Se bloquea el negocio: dos asignaciones a la vez verían el total sin la otra y pasarían el tope.
    public function asignar(int $negocioId, int $userId, float $limite, ?int $porQuien = null): StoreCredit
    {
        if ($limite < 0) {
            throw new RuntimeException('El cupo no puede ser negativo.');
        }

        return DB::transaction(function () use ($negocioId, $userId, $limite, $porQuien) {
            $negocio = Business::whereKey($negocioId)->lockForUpdate()->first();

            if (! $negocio) {
                throw new RuntimeException('Negocio no encontrado.');
            }

            if (! $this->estaAfiliado($negocioId, $userId) && ! $this->afiliarSiEsEmpleado($negocioId, $userId)) {
                throw new RuntimeException('Solo puedes dar crédito a clientes afiliados a tu negocio.');
            }

            $tope = $negocio->credit_debt_cap;

            if ($tope === null || (float) $tope <= 0) {
                throw new RuntimeException('Tu negocio todavía no tiene crédito habilitado. Pídeselo al equipo de VeciPa’Ya.');
            }

            $otros = $this->asignadoPorLaTienda($negocioId, $userId);

            if ($otros + $limite > (float) $tope + 0.005) {
                throw new RuntimeException(sprintf(
                    'Tu tope para dar crédito es %s y ya asignaste %s a otros clientes: a este le puedes dar hasta %s.',
                    $this->pesos((float) $tope),
                    $this->pesos($otros),
                    $this->pesos(max(0.0, (float) $tope - $otros)),
                ));
            }

            $credito = StoreCredit::firstOrNew(['business_id' => $negocioId, 'user_id' => $userId]);
            $credito->credit_limit = (string) $limite;
            $credito->created_by ??= $porQuien;
            $credito->save();

            return $credito;
        });
    }

    // El empleado es cliente de su tienda aunque la marca no se haya puesto todavía (ADR-011).
    private function afiliarSiEsEmpleado(int $negocioId, int $userId): bool
    {
        $empleados = app(EmpleadoComoCliente::class);

        if (! $empleados->esEmpleado($userId, $negocioId)) {
            return false;
        }

        $empleados->vincular($userId, $negocioId);

        return true;
    }

    // Dentro de la transacción del pedido: el pago nace cobrado y el cargo entra al fiado (ADR-006 §4).
    public function cobrar(OrdersSales $venta, int $userId, ?int $porQuien = null, ?float $monto = null): StoreCreditMovement
    {
        $negocioId = (int) $venta->business_id;
        // Con saldo a favor, el fiado cubre solo lo que falta.
        $total = round($monto ?? (float) $venta->total, 2);

        if (! $this->estaAfiliado($negocioId, $userId)) {
            throw new RuntimeException('Para pagar con crédito tienes que estar afiliado a este negocio.');
        }

        $credito = StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->lockForUpdate()->first();

        if (! $credito || (float) $credito->credit_limit <= 0) {
            throw new RuntimeException('Este negocio no te ha dado crédito.');
        }

        $tope = Business::whereKey($negocioId)->value('credit_debt_cap');

        // Con el fiado apagado por VeciPa'Ya no nace deuda nueva; la que hay sigue en pie.
        $apagado = ModulosDeLaTienda::apagado($negocioId, 'creditos');

        if ($apagado || $tope === null || (float) $tope <= 0 || $this->deudaDeLaTienda($negocioId) >= (float) $tope) {
            throw new RuntimeException('Por ahora este negocio no está vendiendo a crédito. Elige otro método de pago.');
        }

        $disponible = max(0.0, (float) $credito->credit_limit - $this->usado($credito->id));

        // El trigger también lo rechaza; aquí se dice con palabras y sin dañar la transacción.
        if ($total > $disponible + 0.005) {
            throw new RuntimeException(sprintf(
                'Tu crédito disponible en este negocio es %s y el pedido cuesta %s.',
                $this->pesos($disponible),
                $this->pesos($total),
            ));
        }

        $pago = Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $negocioId,
            'payment_method_id' => self::METODO,
            'amount' => $total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'succeeded',
            'paid_at' => now(),
            'idempotency_key' => 'pedido:'.$venta->id,
        ]);

        return StoreCreditMovement::create([
            'store_credit_id' => $credito->id,
            'type' => StoreCreditMovement::CONSUMO,
            'amount' => $total,
            'sale_id' => $venta->id,
            'payment_id' => $pago->id,
            'created_by' => $porQuien ?? $userId,
        ]);
    }

    // Sin clientes con cupo no hay a quién fiarle: el Mostrador no ofrece la forma.
    public function sePuedeFiarEnElMostrador(int $negocioId): bool
    {
        return (bool) $this->resumenDeLaTienda($negocioId)['puede_vender']
            && StoreCredit::where('business_id', $negocioId)->where('credit_limit', '>', 0)->exists();
    }

    // Decisión del dueño (2026-12-29): si pasa el cupo no se vende, y se dice cuánto le queda.
    public function fiarEnElMostrador(OrdersSales $venta, int $userId, int $porQuien): StoreCreditMovement
    {
        $negocioId = (int) $venta->business_id;
        $total = round((float) $venta->total, 2);
        $nombre = $this->primerNombre($userId);
        $credito = StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->lockForUpdate()->first();

        if (! $credito || (float) $credito->credit_limit <= 0) {
            throw new NoSeFia("{$nombre} no tiene cupo de fiado en tu tienda.");
        }

        if (! $this->resumenDeLaTienda($negocioId)['puede_vender']) {
            throw new NoSeFia('Por ahora tu tienda no puede fiar. Cobra de otra forma.');
        }

        $disponible = max(0.0, (float) $credito->credit_limit - $this->usado($credito->id));

        if ($total > $disponible + 0.005) {
            throw new NoSeFia(sprintf('A %s le quedan %s de cupo.', $nombre, $this->pesos($disponible)));
        }

        $pago = Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $negocioId,
            'payment_method_id' => self::METODO,
            'amount' => $total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'succeeded',
            'paid_at' => now(),
            'idempotency_key' => 'mostrador:'.$venta->id,
        ]);

        return StoreCreditMovement::create([
            'store_credit_id' => $credito->id,
            'type' => StoreCreditMovement::CONSUMO,
            'amount' => $total,
            'sale_id' => $venta->id,
            'payment_id' => $pago->id,
            'created_by' => $porQuien,
        ]);
    }

    private function primerNombre(int $userId): string
    {
        $nombre = trim((string) DB::table('users')->where('id', $userId)->value('name'));

        return $nombre === '' ? 'Este cliente' : explode(' ', $nombre)[0];
    }

    // Al cancelar: devolución total del pago a crédito y su reverso en el fiado. Idempotente.
    public function reversar(OrdersSales $venta, ?int $porQuien = null, string $motivo = 'Pedido cancelado'): ?StoreCreditMovement
    {
        $cargo = StoreCreditMovement::where('sale_id', $venta->id)->where('type', StoreCreditMovement::CONSUMO)->first();

        if ($cargo === null || StoreCreditMovement::where('sale_id', $venta->id)->where('type', StoreCreditMovement::REVERSO)->exists()) {
            return null;
        }

        $devolucion = PaymentRefund::create([
            'payment_id' => $cargo->payment_id,
            'amount' => $cargo->amount,
            'status' => 'succeeded',
            'idempotency_key' => 'cancelacion:'.$venta->id,
            'reason' => mb_substr($motivo, 0, 500),
            'requested_by' => $porQuien,
            'confirmed_at' => now(),
        ]);

        return StoreCreditMovement::create([
            'store_credit_id' => $cargo->store_credit_id,
            'type' => StoreCreditMovement::REVERSO,
            'amount' => -1 * (float) $cargo->amount,
            'sale_id' => $venta->id,
            'refund_id' => $devolucion->id,
            'created_by' => $porQuien,
        ]);
    }

    // El comprador le pagó a la tienda por fuera de la app: se libera ese valor del cupo.
    public function abonar(
        int $negocioId,
        int $userId,
        float $monto,
        ?int $porQuien = null,
        ?string $nota = null,
        ?int $comprobanteId = null,
        ?string $comoPago = null,
    ): StoreCreditMovement {
        if ($monto <= 0) {
            throw new RuntimeException('El abono tiene que ser mayor a cero.');
        }

        return DB::transaction(function () use ($negocioId, $userId, $monto, $porQuien, $nota, $comprobanteId, $comoPago) {
            $credito = StoreCredit::where('business_id', $negocioId)->where('user_id', $userId)->lockForUpdate()->first();

            if (! $credito) {
                throw new RuntimeException('Este cliente no tiene crédito en tu negocio.');
            }

            $usado = $this->usado($credito->id);

            if ($monto > $usado + 0.005) {
                throw new RuntimeException(sprintf('El cliente debe %s: el abono no puede ser mayor.', $this->pesos($usado)));
            }

            return StoreCreditMovement::create([
                'store_credit_id' => $credito->id,
                'type' => StoreCreditMovement::ABONO,
                'amount' => -1 * round($monto, 2),
                'notes' => $nota,
                'receipt_media_id' => $comprobanteId,
                'created_by' => $porQuien,
                'paid_with' => $comoPago,
            ]);
        });
    }

    // Lo abonado en efectivo en el día: está en la caja aunque no sea venta de hoy.
    public function abonadoEnEfectivo(int $negocioId, CarbonInterface $desde, CarbonInterface $hasta): float
    {
        return round((float) -DB::table('store_credit_movements as m')
            ->join('store_credits as c', 'c.id', '=', 'm.store_credit_id')
            ->where('c.business_id', $negocioId)->where('m.type', StoreCreditMovement::ABONO)
            ->where('m.paid_with', 'efectivo')->whereBetween('m.created_at', [$desde, $hasta])
            ->sum('m.amount'), 2);
    }

    private function pesos(float $valor): string
    {
        return '$'.number_format($valor, 0, ',', '.');
    }
}
