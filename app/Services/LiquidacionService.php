<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Operacion\CashDeposit;
use App\Models\Operacion\Payout;
use App\Models\Operacion\Settlement;
use App\Models\Operacion\SettlementAdjustment;
use App\Models\Operacion\SettlementItem;
use App\Models\Order\DescuentoDeLaVenta;
use App\Models\Order\OrdersSales;
use App\Services\Devoluciones\DevolucionesEnElCorte;
use App\Services\Devoluciones\SaldoAFavor;
use App\Support\FiltroDeFechas;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

// ADR-009 §2: el corte reúne ventas completadas y cobradas; aprobarlo y girarle son pasos aparte.
class LiquidacionService
{
    /** @param string $tipo 'business' | 'domiciliary' (el nombre de la API) */
    public function generar(string $tipo, int $destinatarioId, string $desde, string $hasta, ?int $creadoPor = null): Settlement
    {
        $tipoV3 = Settlement::TIPOS[$tipo] ?? throw new RuntimeException('Tipo de liquidación no válido.');

        return DB::transaction(function () use ($tipoV3, $destinatarioId, $desde, $hasta, $creadoPor) {
            if ($tipoV3 === 'courier') {
                // Dos cortes a la vez partirían del mismo saldo anterior y cobrarían el efectivo dos veces.
                DB::table('couriers')->where('id', $destinatarioId)->lockForUpdate()->first();
            }

            $ventas = $this->ventasSinLiquidar($tipoV3, $destinatarioId, $desde, $hasta)->get();

            if ($ventas->isEmpty()) {
                throw new RuntimeException('No hay pedidos entregados sin liquidar en ese periodo.');
            }

            $liq = Settlement::create([
                'type' => $tipoV3,
                'business_id' => $tipoV3 === 'business' ? $destinatarioId : null,
                'courier_id' => $tipoV3 === 'courier' ? $destinatarioId : null,
                'period_start' => $desde,
                'period_end' => $hasta,
                'status' => 'draft',
                'created_by' => $creadoPor,
            ]);

            $t = ['gross' => 0.0, 'delivery' => 0.0, 'discounts' => 0.0, 'net' => 0.0, 'retenido' => 0.0, 'credito' => 0.0,
                'en_tienda' => 0.0];
            $devoluciones = $tipoV3 === 'business'
                ? app(DevolucionesEnElCorte::class)->tomar($destinatarioId, (int) $liq->id, $ventas->pluck('id')->all())
                : ['por_venta' => [], 'comision' => [], 'tarde' => 0.0, 'total' => 0.0];

            foreach ($ventas as $v) {
                [$bruto, $domicilio, $descuento, $neto, $retenido, $credito] = $this->repartir($tipoV3, $v);
                // Lo devuelto de este pedido sale de su renglón; la comisión ya va recalculada ahí.
                $devuelto = (float) ($devoluciones['por_venta'][$v->id] ?? 0.0);
                $neto = round($neto - $devuelto, 2);
                $retenido -= (float) ($devoluciones['comision'][$v->id] ?? 0.0);

                SettlementItem::create([
                    'settlement_id' => $liq->id, 'sale_id' => $v->id, 'settlement_type' => $tipoV3, 'gross' => $bruto,
                    'delivery_fee' => $domicilio, 'discount' => $descuento, 'credit' => $credito, 'net' => $neto,
                    'returned' => $devuelto,
                ]);

                // Lo cobrado con QR no es pedido: el corte de antes lo sumaba aparte (`counter_qr`).
                if ($v->channel !== 'pos') {
                    $t['gross'] += $bruto;
                    $t['delivery'] += $domicilio;
                    $t['discounts'] += $descuento;
                    $t['retenido'] += $retenido;
                    $t['credito'] += $credito;
                }
                $t['net'] += $neto;
                // Recogido y pagado en efectivo en la tienda: esa plata ya la tiene, no se le gira otra vez.
                if ($tipoV3 === 'business') {
                    $t['en_tienda'] += self::efectivoCobradoEnLaTienda($v);
                }
            }

            $arrastre = $tipoV3 === 'business' ? app(CreditoDeTienda::class)->corteEnRojoPendiente($destinatarioId) : null;
            [$saldo, $cobrado] = [null, 0.0];
            if ($tipoV3 === 'courier') {
                [$saldo, $cobrado, $arrastre] = $this->efectivoDelDomiciliario($destinatarioId);
            }
            $arrastrado = $arrastre !== null && $arrastre->id !== $liq->id ? (float) $arrastre->net_payable : 0.0;

            $mostrador = $tipoV3 === 'business'
                ? $this->tomarEntregasDelMostrador($destinatarioId, (int) $liq->id, $hasta) + $t['en_tienda']
                : 0.0;

            // El tope de la V3 exige neto = ventas + arrastre: mostrador, efectivo y lo devuelto tarde van ahí.
            $tarde = $devoluciones['tarde'];
            $liq->update([
                'credit_sales' => round($t['credito'], 2),
                'returns_total' => $devoluciones['total'],
                'carried_in' => round($arrastrado - $mostrador - $cobrado - $tarde, 2),
                'carried_from_id' => $arrastrado !== 0.0 ? $arrastre?->id : null,
                'gross' => round($t['gross'], 2),
                'delivery_fees' => round($t['delivery'], 2),
                'discounts' => round($t['discounts'], 2),
                'platform_fee' => round($t['retenido'], 2),
                'cash_balance' => $saldo,
                'cash_charged' => $tipoV3 === 'courier' ? $cobrado : null,
                'net_payable' => round($t['net'] + $arrastrado - $mostrador - $cobrado - $tarde, 2),
            ]);

            return Settlement::conCuentas()->findOrFail($liq->id);
        });
    }

    public function aprobar(Settlement $liq): void
    {
        $liq->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
    }

    // Un solo paso para pagar el corte entero: si el giro falla, el corte sigue en borrador.
    public function aprobarYGirarTodo(Settlement $liq, string $canal, string $referencia, ?string $clave = null): Payout
    {
        return DB::transaction(function () use ($liq, $canal, $referencia, $clave) {
            $corte = Settlement::whereKey($liq->id)->lockForUpdate()->firstOrFail();

            if (! $corte->editable()) {
                throw new RuntimeException('Este corte ya no está en borrador: registra el giro aparte.');
            }

            $this->aprobar($corte);

            return $this->girar($corte, $corte->pendiente(), $canal, $referencia, $clave);
        });
    }

    // Anular libera sus ventas, lo del mostrador y las devoluciones para el próximo corte.
    public function anular(Settlement $liq): void
    {
        DB::transaction(function () use ($liq) {
            if ($this->otroDependeDe($liq)) {
                throw new RuntimeException('Otro corte posterior partió de este. Anula primero el más reciente.');
            }

            SettlementItem::where('settlement_id', $liq->id)->delete();
            CashDeposit::where('settlement_id', $liq->id)->update(['settlement_id' => null]);
            DB::table('returns')->where('settlement_id', $liq->id)->update(['settlement_id' => null]);
            $liq->forceFill(['status' => 'cancelled'])->save();
        });
    }

    // Si otro arrastró su rojo o partió de su saldo, anularlo cobra dos veces o pierde el efectivo.
    private function otroDependeDe(Settlement $liq): bool
    {
        $partioDeSuSaldo = $liq->type === 'courier' && $liq->cash_balance !== null;

        return Settlement::where('status', '!=', 'cancelled')
            ->where(fn ($q) => $q->where('carried_from_id', $liq->id)
                ->when($partioDeSuSaldo, fn ($q) => $q->orWhere(fn ($q) => $q->where('type', 'courier')
                    ->where('courier_id', $liq->courier_id)->where('id', '>', $liq->id)->whereNotNull('cash_balance'))))
            ->exists();
    }

    // Ajuste manual del borrador: no toca ventas y entra al neto por el arrastre, como el mostrador.
    public function agregarAjuste(Settlement $liq, float $monto, string $motivo, int $autor): SettlementAdjustment
    {
        return DB::transaction(function () use ($liq, $monto, $motivo, $autor) {
            $corte = $this->bloquearBorrador($liq);
            $monto = round($monto, 2);

            $ajuste = SettlementAdjustment::create([
                'settlement_id' => $corte->id, 'amount' => $monto, 'reason' => trim($motivo), 'created_by' => $autor,
            ]);
            $this->moverNeto($corte, $monto);

            return $ajuste;
        });
    }

    // Anular deja el renglón en el historial con quién y cuándo; el neto vuelve a como estaba.
    public function anularAjuste(Settlement $liq, int $ajusteId, int $autor): SettlementAdjustment
    {
        return DB::transaction(function () use ($liq, $ajusteId, $autor) {
            $corte = $this->bloquearBorrador($liq);
            $ajuste = SettlementAdjustment::where('settlement_id', $corte->id)->whereKey($ajusteId)->lockForUpdate()->first()
                ?? throw new RuntimeException('Ese ajuste no es de este corte.');

            if ($ajuste->voided_at !== null) {
                throw new RuntimeException('Ese ajuste ya estaba anulado.');
            }

            $ajuste->forceFill(['voided_at' => now(), 'voided_by' => $autor])->save();
            $this->moverNeto($corte, -(float) $ajuste->amount);
            // Si era una devolución tardía, queda suelta para que la tome el próximo corte.
            if ($ajuste->return_id !== null) {
                DB::table('returns')->where('id', $ajuste->return_id)->update(['settlement_id' => null]);
                $corte->forceFill(['returns_total' => round((float) $corte->returns_total + (float) $ajuste->amount, 2)])->save();
            }

            return $ajuste;
        });
    }

    private function bloquearBorrador(Settlement $liq): Settlement
    {
        $corte = Settlement::whereKey($liq->id)->lockForUpdate()->firstOrFail();

        if (! $corte->editable()) {
            throw new RuntimeException('Solo se ajusta un corte en borrador. Si ya se aprobó, corrige la diferencia en el siguiente.');
        }

        return $corte;
    }

    private function moverNeto(Settlement $corte, float $monto): void
    {
        $corte->forceFill([
            'carried_in' => round((float) $corte->carried_in + $monto, 2),
            'net_payable' => round((float) $corte->net_payable + $monto, 2),
        ])->save();
    }

    // Un giro de un corte aprobado; si la referencia ya se usó, es el mismo giro y no se repite.
    public function girar(Settlement $liq, float $monto, string $canal, string $referencia, ?string $clave = null): Payout
    {
        $proveedor = Settlement::CANALES_DE_GIRO[$canal] ?? throw new RuntimeException('Canal de giro no válido.');

        if ($liq->status !== 'approved') {
            throw new RuntimeException('Primero aprueba el corte; después registras el giro.');
        }

        if ((float) $liq->net_payable <= 0) {
            throw new RuntimeException('Este corte no tiene saldo a favor: no hay nada que girar.');
        }

        if ($monto <= 0 || round($monto, 2) > $liq->pendiente()) {
            throw new RuntimeException('El giro no puede pasar de lo pendiente ('.number_format($liq->pendiente(), 2, '.', '').').');
        }

        try {
            return DB::transaction(fn () => Payout::create([
                'settlement_id' => $liq->id,
                'amount' => round($monto, 2),
                'status' => 'paid',
                'provider' => $proveedor,
                'provider_reference' => $referencia,
                'idempotency_key' => $clave ?? (string) Str::uuid(),
                'paid_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException) {
            throw new RuntimeException('Esa referencia ya está registrada en otro giro.');
        }
    }

    // Completadas y cobradas, sin corte del mismo tipo: anular un corte borra sus filas y las libera.
    public function ventasSinLiquidar(string $tipoV3, ?int $destinatarioId, string $desde, string $hasta): Builder
    {
        $q = DB::table('sales as s')
            ->where('s.status', 'completed')
            ->whereNotExists(fn ($i) => $i->from('settlement_items as si')->whereColumn('si.sale_id', 's.id')
                ->where('si.settlement_type', $tipoV3)->selectRaw('1'))
            // También lo pedido antes y entregado en el período: si no, nunca entra a un corte.
            ->where(fn ($w) => $w
                ->where(fn ($q) => FiltroDeFechas::hasta(FiltroDeFechas::desde($q, 's.created_at', $desde), 's.created_at', $hasta))
                ->orWhere(fn ($q) => FiltroDeFechas::hasta(FiltroDeFechas::desde(
                    FiltroDeFechas::antesDe($q, 's.created_at', $desde), 's.completed_at', $desde), 's.completed_at', $hasta)))
            ->orderBy('s.id')
            ->select(['s.id', 's.business_id', 's.channel', 's.fulfillment_type', 's.subtotal', 's.delivery_fee', 's.courier_fee', 's.discount',
                's.platform_fee', 's.total', 'cobro.payment_method_id as methods_id', 'cobro.gateway_fee',
                DB::raw(DescuentoDeLaVenta::pagadoPorSql('business', 's.id').' as discount_business'),
                DB::raw(SaldoAFavor::pagadoSql('s.id').' as pagado_con_saldo')])
            ->joinLateral(DB::table('payments as p')->whereColumn('p.sale_id', 's.id')->where('p.status', 'succeeded')
                ->orderByDesc('p.id')->limit(1)->select(['p.payment_method_id', 'p.gateway_fee']), 'cobro');

        if ($tipoV3 === 'business') {
            // Pedidos de la app y del chat, y el QR del mostrador: Bold lo recibió por la tienda.
            return $q->when($destinatarioId !== null, fn ($q) => $q->where('s.business_id', $destinatarioId))
                ->where(fn ($w) => $w->whereIn('s.channel', OrdersSales::CANALES_DE_PEDIDO)
                    ->orWhere(fn ($w) => $w->where('s.channel', 'pos')->whereIn('cobro.payment_method_id', PagoEnLinea::DE_BOLD)));
        }

        $entregado = fn ($e) => $e->from('delivery_assignments as a')
            ->join('delivery_events as e', 'e.delivery_assignment_id', '=', 'a.id')
            ->whereColumn('a.sale_id', 's.id')->where('e.event_type', 'delivered')
            ->when($destinatarioId !== null, fn ($e) => $e->where('a.courier_id', $destinatarioId))->selectRaw('1');

        return $q->whereIn('s.channel', OrdersSales::CANALES_DE_PEDIDO)->whereExists($entregado)
            ->addSelect(DB::raw("(SELECT a.courier_id FROM delivery_assignments a JOIN delivery_events e ON e.delivery_assignment_id = a.id WHERE a.sale_id = s.id AND e.event_type = 'delivered' ORDER BY a.id DESC LIMIT 1) as courier_id"));
    }

    // Lo que el domiciliario ya le entregó a la tienda en la mano: la tienda ya tiene esa plata.
    private function tomarEntregasDelMostrador(int $negocioId, int $liqId, string $hasta): float
    {
        $entregas = CashDeposit::where('business_id', $negocioId)
            ->where('channel', CashDeposit::MOSTRADOR)
            ->where('status', CashDeposit::CONFIRMADA)
            ->whereNull('settlement_id')
            // Lo entregado después del último día es de un pedido del corte siguiente.
            ->tap(fn ($q) => FiltroDeFechas::hasta($q, 'deposited_at', $hasta))
            ->lockForUpdate()
            ->get(['id', 'amount']);

        if ($entregas->isNotEmpty()) {
            CashDeposit::whereIn('id', $entregas->pluck('id'))->update(['settlement_id' => $liqId]);
        }

        return round((float) $entregas->sum('amount'), 2);
    }

    // Lo que le toca a la tienda por una venta; el Cierre del día usa este mismo cálculo.
    public static function netoParaLaTienda(object $v): float
    {
        // Decisión del dueño (2026-12-23): Bold lo paga VeciPa'Ya; a la tienda se le quita solo el 1,5 %.
        if ($v->channel === 'pos') {
            return round((float) $v->total - (float) ($v->platform_fee ?? 0), 2);
        }

        return round((float) $v->subtotal - (float) $v->discount_business - (float) $v->platform_fee - self::fiado($v)
            - self::conSaldo($v), 2);
    }

    // El saldo a favor lo guarda la tienda (dueño, 2026-12-28): lo pagado con él ya es suyo.
    public static function conSaldo(object $v): float
    {
        return round((float) ($v->pagado_con_saldo ?? 0), 2);
    }

    // Lo que el cliente le quedó debiendo a la tienda: el total menos lo que pagó con saldo a favor.
    public static function fiado(object $v): float
    {
        return (int) ($v->methods_id ?? 0) === CreditoDeTienda::METODO ? self::sinElSaldo($v) : 0.0;
    }

    // Lo pagado con saldo no se cobró hoy: no es fiado ni efectivo recibido, va en `conSaldo`.
    private static function sinElSaldo(object $v): float
    {
        return round((float) $v->total - (float) ($v->pagado_con_saldo ?? 0), 2);
    }

    // El efectivo del pedido recogido y pagado en la tienda: no llega como entrega del mostrador.
    public static function efectivoCobradoEnLaTienda(object $v): float
    {
        $enEfectivo = (int) ($v->methods_id ?? 0) === 1;

        return $v->channel !== 'pos' && $enEfectivo && ($v->fulfillment_type ?? null) === 'pickup'
            ? self::sinElSaldo($v)
            : 0.0;
    }

    /** @return array{0: float, 1: float, 2: float, 3: float, 4: float, 5: float} */
    private function repartir(string $tipoV3, object $v): array
    {
        if ($v->channel === 'pos') {
            return [(float) $v->total, 0.0, 0.0, self::netoParaLaTienda($v), 0.0, 0.0];
        }

        if ($tipoV3 === 'business') {
            $credito = self::fiado($v);
            $subtotal = (float) $v->subtotal;
            // ADR-009 hecho 40: el de la plataforma o del anunciante no se le cobra a la tienda.
            $descuento = (float) $v->discount_business;
            $retencion = (float) $v->platform_fee;

            return [$subtotal, 0.0, $descuento, self::netoParaLaTienda($v), $retencion, $credito];
        }

        // Al domiciliario el renglón le paga solo la comisión; el efectivo se cobra en el corte.
        return [0.0, (float) $v->delivery_fee, 0.0, round((float) $v->courier_fee, 2), 0.0, 0.0];
    }

    /** @return array{0: float, 1: float, 2: ?Settlement} saldo, efectivo cobrado, rojo a arrastrar */
    private function efectivoDelDomiciliario(int $courierId): array
    {
        // Los cortes migrados no tienen saldo: restaban todo lo recaudado y no sirven de punto de partida.
        $vivos = Settlement::where('type', 'courier')
            ->where('courier_id', $courierId)
            ->where('status', '!=', 'cancelled')
            ->whereNotNull('cash_balance');

        $previo = (clone $vivos)->orderByDesc('id')->first();

        $rojo = (clone $vivos)
            ->where('net_payable', '<', 0)
            ->whereNotExists(fn ($q) => $q->from('settlements as s2')
                ->whereColumn('s2.carried_from_id', 'settlements.id')
                ->where('s2.status', '!=', 'cancelled')
                ->selectRaw('1'))
            ->orderByDesc('id')
            ->first();

        $saldo = app(CustodiaDeEfectivo::class)->saldo($courierId);

        // Solo lo que cambió desde el corte anterior: lo consignado o entregado en la tienda ya bajó.
        return [$saldo, round($saldo - (float) ($previo->cash_balance ?? 0), 2), $rojo];
    }
}
