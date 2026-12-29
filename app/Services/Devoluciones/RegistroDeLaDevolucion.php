<?php

declare(strict_types=1);

namespace App\Services\Devoluciones;

use App\Exceptions\DevolucionNoPermitida;
use App\Models\Operacion\StoreCreditMovement;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentRefund;
use App\Services\CreditoDeTienda;
use App\Services\PagoEnLinea;
use App\Services\Ventas\CajaAutomatica;
use App\Support\ComisionDeBold;
use Illuminate\Support\Facades\DB;

// Escribe una devolución entera: renglones, estante, plata por su destino y las cifras del corte.
class RegistroDeLaDevolucion
{
    public const SALDO = 'saldo';

    public const EFECTIVO = 'efectivo';

    public const MEDIO_ORIGINAL = 'medio_original';

    public const TRANSFERENCIA = 'transferencia';

    // Marcas en `provider_refund_id`, como `void:` y `manual:`: dicen por dónde salió la plata.
    public const POR_SALDO = 'saldo:';

    public const POR_CAJA = 'caja:';

    public const POR_FIADO = 'fiado:';

    // La transferencia del Mostrador la hace el tendero: queda pendiente hasta que la marque hecha.
    public const POR_LA_TIENDA = 'tienda:';

    public function __construct(
        private readonly CuentaDeLaDevolucion $cuenta,
        private readonly SaldoAFavor $saldo,
        private readonly CajaAutomatica $caja,
    ) {}

    // Va dentro de una transacción: si algo falla, no queda media devolución.
    /**
     * @param  list<array{linea_id: int, cantidad: float, al_estante?: float|null}>  $pedidas
     * @return array{id: int, venta_id: int, monto: float, destino: string, estado: string, por_bold: list<int>, plan: array<string, mixed>}
     */
    public function registrar(OrdersSales $venta, array $pedidas, string $destino, string $motivo, ?string $nota, int $quien): array
    {
        $venta = OrdersSales::whereKey($venta->id)->lockForUpdate()->firstOrFail();

        if ($venta->status !== 'completed') {
            throw new DevolucionNoPermitida('Solo se devuelve lo que ya se cobró y se entregó.');
        }

        app(MismoDia::class)->exigir($venta);

        $causa = in_array($motivo, CuentaDeLaDevolucion::MOTIVOS_DE_LA_TIENDA, true) ? 'tienda' : 'cliente';
        $plan = $this->cuenta->plan($venta, $pedidas, $motivo === 'danado');
        $cifras = $this->cuenta->venta($venta);
        $piezas = $this->repartir($venta, $plan['monto']);
        $destinoReal = $this->destinoReal($destino, $piezas);
        $comprador = $this->comprador($venta);
        $aSaldo = $destinoReal === self::SALDO
            || collect($piezas)->contains(fn ($p) => self::destinoDeLaPieza($destinoReal, $p[0]) === self::SALDO);

        if ($aSaldo && $comprador === null) {
            throw new DevolucionNoPermitida('Esta venta no tiene cliente: el saldo a favor necesita a quién abonarlo.');
        }

        $laTransfiereLaTienda = self::laTransfiereLaTienda($venta, $destinoReal);
        [$comisionBold, $quienPaga] = $laTransfiereLaTienda ? [0.0, null] : $this->comisionDeBold($destinoReal, $piezas, $causa);
        $ponLaTienda = $this->loQuePoneLaTienda($venta, $destinoReal, $piezas);
        $ajuste = $cifras->al_corte
            ? round($plan['tienda'] - $plan['comision_devuelta'] + ($quienPaga === 'store' ? $comisionBold : 0.0) - $ponLaTienda, 2)
            : 0.0;

        $id = (int) DB::table('returns')->insertGetId([
            'sale_id' => $venta->id, 'business_id' => $venta->business_id, 'status' => 'requested', 'requested_by' => $quien,
            'reason' => $motivo, 'cause' => $causa, 'notes' => $nota !== null ? mb_substr($nota, 0, 300) : null,
            'destination' => $destinoReal, 'amount' => $plan['monto'], 'store_amount' => $plan['tienda'],
            'platform_fee_back' => $plan['comision_devuelta'], 'gateway_fee' => $comisionBold,
            'gateway_fee_payer' => $comisionBold > 0 ? $quienPaga : null, 'paid_by_store' => $ponLaTienda,
            'settlement_adjustment' => $ajuste, 'damaged_cost' => $plan['costo_danado'],
        ]);

        $this->renglones($id, $venta, $plan['lineas'], $quien);
        $porBold = [];

        foreach ($piezas as [$pago, $monto]) {
            $refund = $this->devolverPlata($id, $venta, $pago, $monto, self::destinoDeLaPieza($destinoReal, $pago), $comprador, $quien);
            if ($refund->status === 'pending' && (int) $pago->payment_method_id === Payment::METODO_TARJETA) {
                $porBold[] = (int) $refund->id;
            }
        }

        $estado = $this->cerrarSiYa($id);

        return ['id' => $id, 'venta_id' => (int) $venta->id, 'monto' => $plan['monto'], 'destino' => $destinoReal,
            'estado' => $estado, 'por_bold' => $porBold, 'plan' => $plan];
    }

    // Decisión del dueño: en el Mostrador la plata la tiene la tienda, así que ella transfiere.
    public static function laTransfiereLaTienda(OrdersSales $venta, string $destino): bool
    {
        return $venta->channel === 'pos' && $destino === self::TRANSFERENCIA;
    }

    // Cuando ya no queda plata en camino, la devolución se cierra; la llaman también Bold y el panel.
    public function cerrarSiYa(int $devolucionId): string
    {
        $pendiente = DB::table('payment_refunds')->where('return_id', $devolucionId)->where('status', 'pending')->exists();
        $estado = (string) DB::table('returns')->where('id', $devolucionId)->value('status');

        if ($pendiente || $estado !== 'approved') {
            return $estado;
        }

        DB::table('returns')->where('id', $devolucionId)->update(['status' => 'completed', 'resolved_at' => now()]);

        return 'completed';
    }

    /** @param list<array{linea: object, cantidad: float, al_estante: float, valor: float}> $lineas */
    private function renglones(int $id, OrdersSales $venta, array $lineas, int $quien): void
    {
        $guardadas = [];
        foreach ($lineas as $l) {
            $guardadas[] = [$l, (int) DB::table('return_items')->insertGetId([
                'return_id' => $id, 'sale_id' => $venta->id, 'sale_item_id' => $l['linea']->id,
                'quantity' => $l['cantidad'], 'restock_quantity' => $l['al_estante'],
            ])];
        }

        // Aprobada antes de mover: la base solo deja volver al estante lo de una devolución aprobada.
        DB::table('returns')->where('id', $id)->update(['status' => 'approved']);

        foreach ($guardadas as [$l, $renglon]) {
            if ($l['al_estante'] <= 0) {
                continue;
            }
            $lote = DB::table('inventory_movements')->where('sale_item_id', $l['linea']->id)->where('movement_type', 'sale')
                ->orderByDesc('id')->value('batch_id');
            DB::table('inventory_movements')->insert([
                'business_product_id' => $l['linea']->business_product_id, 'batch_id' => $lote,
                'sale_item_id' => $l['linea']->id, 'return_item_id' => $renglon, 'movement_type' => 'return_in',
                'quantity_delta' => $l['al_estante'], 'unit_cost' => $l['linea']->unit_cost,
                'event_key' => 'devolucion:linea:'.$renglon, 'notes' => 'Devolución de la venta #'.$venta->id,
                'created_by' => $quien,
            ]);
        }
    }

    /** @return list<array{0: object, 1: float}> cada pago cobrado con la parte que le toca, del último al primero */
    private function repartir(OrdersSales $venta, float $monto): array
    {
        $pagos = DB::table('payments')->where('sale_id', $venta->id)->where('status', 'succeeded')->orderByDesc('id')
            ->lockForUpdate()->get(['id', 'payment_method_id', 'amount', 'provider']);
        $piezas = [];
        $falta = $monto;

        foreach ($pagos as $pago) {
            $usado = (float) DB::table('payment_refunds')->where('payment_id', $pago->id)->whereIn('status', ['pending', 'succeeded'])->sum('amount');
            $parte = round(min($falta, (float) $pago->amount - $usado), 2);
            if ($parte > 0) {
                $piezas[] = [$pago, $parte];
                $falta = round($falta - $parte, 2);
            }
        }

        if ($piezas === [] || $falta > 0) {
            throw new DevolucionNoPermitida('A esta venta ya no le queda plata por devolver.');
        }

        return $piezas;
    }

    /** @param list<array{0: object, 1: float}> $piezas */
    private function destinoReal(string $destino, array $piezas): string
    {
        // El efectivo vuelve por la caja y lo pagado con saldo, al saldo: es su «medio original».
        $metodo = (int) $piezas[0][0]->payment_method_id;

        return match (true) {
            $destino === self::MEDIO_ORIGINAL && $metodo === 1 => self::EFECTIVO,
            $destino === self::MEDIO_ORIGINAL && $metodo === SaldoAFavor::METODO => self::SALDO,
            default => $destino,
        };
    }

    // Lo pagado con saldo vuelve al saldo y lo fiado rebaja la deuda, vaya a donde vaya el resto.
    private static function destinoDeLaPieza(string $destino, object $pago): string
    {
        return match ((int) $pago->payment_method_id) {
            SaldoAFavor::METODO => self::SALDO,
            CreditoDeTienda::METODO => self::MEDIO_ORIGINAL,
            default => $destino,
        };
    }

    // Lo que pone o guarda la tienda (caja, su transferencia, fiado o saldo), pieza por pieza.
    /** @param list<array{0: object, 1: float}> $piezas */
    private function loQuePoneLaTienda(OrdersSales $venta, string $destino, array $piezas): float
    {
        $suma = 0.0;
        foreach ($piezas as [$pago, $monto]) {
            $suyo = self::destinoDeLaPieza($destino, $pago);
            $fiado = $suyo === self::MEDIO_ORIGINAL && (int) $pago->payment_method_id === CreditoDeTienda::METODO;
            // El saldo a favor lo guarda la tienda (dueño, 28-12): el corte no lo descuenta.
            if ($suyo === self::EFECTIVO || $suyo === self::SALDO || $fiado || self::laTransfiereLaTienda($venta, $suyo)) {
                $suma += $monto;
            }
        }

        return round($suma, 2);
    }

    /**
     * @param  list<array{0: object, 1: float}>  $piezas
     * @return array{0: float, 1: string|null}
     */
    private function comisionDeBold(string $destino, array $piezas, string $causa): array
    {
        if (! in_array($destino, [self::MEDIO_ORIGINAL, self::TRANSFERENCIA], true)) {
            return [0.0, null];
        }

        $comision = 0.0;
        foreach ($piezas as [$pago, $monto]) {
            if ($pago->provider === PagoEnLinea::PROVEEDOR || (int) $pago->payment_method_id === PagoEnLinea::DATAFONO) {
                $comision += ComisionDeBold::estimar((int) $pago->payment_method_id, $monto);
            }
        }

        // Decisión del dueño: si la culpa es de la tienda, se le descuenta; si no, la asume VeciPa'Ya.
        return [round($comision, 2), $comision > 0 ? ($causa === 'tienda' ? 'store' : 'platform') : null];
    }

    private function comprador(OrdersSales $venta): ?int
    {
        $id = $venta->buyer_id === null ? null : DB::table('buyers')->where('id', $venta->buyer_id)->value('user_id');

        return $id === null ? null : (int) $id;
    }

    private function devolverPlata(int $id, OrdersSales $venta, object $pago, float $monto, string $destino, ?int $comprador, int $quien): PaymentRefund
    {
        $metodo = (int) $pago->payment_method_id;
        $porLaTienda = self::laTransfiereLaTienda($venta, $destino);
        $marca = match (true) {
            $porLaTienda => self::POR_LA_TIENDA.$id,
            $destino === self::SALDO => self::POR_SALDO.$id,
            $destino === self::EFECTIVO => self::POR_CAJA.$id,
            $destino === self::MEDIO_ORIGINAL && $metodo === CreditoDeTienda::METODO => self::POR_FIADO.$id,
            default => null,
        };

        $refund = PaymentRefund::create([
            'payment_id' => $pago->id, 'amount' => $monto, 'status' => $marca === null || $porLaTienda ? 'pending' : 'succeeded',
            'provider_refund_id' => $marca, 'idempotency_key' => 'devolucion:'.$id,
            'reason' => 'Devolución de la venta #'.$venta->id, 'requested_by' => $quien,
            'confirmed_at' => $marca === null || $porLaTienda ? null : now(), 'return_id' => $id,
        ]);

        match (true) {
            $porLaTienda => null,
            $destino === self::SALDO => $this->saldo->abonar((int) $venta->business_id, (int) $comprador, $monto, $id, (int) $refund->id, $quien),
            $destino === self::EFECTIVO => $this->sacarDeLaCaja($venta, (int) $refund->id, $monto, $quien),
            $marca !== null => $this->rebajarFiado($venta, (int) $pago->id, (int) $refund->id, $monto, $quien),
            default => null,
        };

        return $refund;
    }

    private function sacarDeLaCaja(OrdersSales $venta, int $refundId, float $monto, int $quien): void
    {
        DB::table('cash_register_movements')->insert([
            'cash_register_session_id' => $this->caja->turno((int) $venta->business_id, $quien),
            'business_id' => $venta->business_id, 'refund_id' => $refundId, 'movement_type' => 'refund',
            'amount_delta' => -$monto, 'event_key' => 'devolucion:'.$refundId,
            'reason' => 'Devolución de la venta #'.$venta->id, 'created_by' => $quien, 'created_at' => now(),
        ]);
    }

    // Pagado con fiado: no sale plata, baja lo que el cliente le debe a la tienda.
    private function rebajarFiado(OrdersSales $venta, int $pagoId, int $refundId, float $monto, int $quien): void
    {
        $cargo = StoreCreditMovement::where('payment_id', $pagoId)->where('type', StoreCreditMovement::CONSUMO)->first()
            // Sin el cargo en el libro no hay deuda que rebajar: mejor decirlo que dejarla a medias.
            ?? throw new DevolucionNoPermitida('No encontramos el fiado de esta venta, así que no se puede rebajar. Escríbenos para revisarla.');
        StoreCreditMovement::create([
            'store_credit_id' => $cargo->store_credit_id, 'type' => StoreCreditMovement::REVERSO, 'amount' => -$monto,
            'sale_id' => $venta->id, 'refund_id' => $refundId, 'created_by' => $quien,
        ]);
    }
}
