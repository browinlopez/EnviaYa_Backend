<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentRefund;
use App\Services\Devoluciones\RegistroDeLaDevolucion;
use DomainException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-006 §3: devoluciones en `payment_refunds`; Bold anula o reembolsa solo la tarjeta.
class DevolucionDelPedido
{
    // Pasada esta hora Bold ya no anula: toca reembolso.
    private const HORA_LIMITE_PARA_ANULAR = 21;

    public const PREFIJO_MANUAL = 'manual:';

    public function __construct(private readonly BoldService $bold) {}

    // Dentro de la cancelación: aparta la devolución total de cada pago cobrado por la pasarela.
    public function apartar(OrdersSales $venta, string $motivo, ?int $porQuien): void
    {
        $pagos = Payment::where('sale_id', $venta->id)->where('status', 'succeeded')
            ->where('provider', PagoEnLinea::PROVEEDOR)->get();

        foreach ($pagos as $pago) {
            $yaApartado = (float) PaymentRefund::where('payment_id', $pago->id)->whereIn('status', ['pending', 'succeeded'])->sum('amount');
            $falta = round((float) $pago->amount - $yaApartado, 2);

            if ($falta <= 0) {
                continue;
            }

            PaymentRefund::create([
                'payment_id' => $pago->id,
                'amount' => $falta,
                'status' => 'pending',
                'idempotency_key' => 'cancelacion:'.$venta->id,
                'reason' => mb_substr($motivo, 0, 500),
                'requested_by' => $porQuien,
            ]);
        }
    }

    // Después del commit; no lanza: una pasarela caída no deshace una cancelación ya hecha.
    public function devolver(OrdersSales $venta, string $motivo): ?string
    {
        $pago = Payment::where('sale_id', $venta->id)->where('provider', PagoEnLinea::PROVEEDOR)
            ->where('status', 'succeeded')->orderByDesc('id')->first();
        $devolucion = $pago === null ? null
            : PaymentRefund::where('payment_id', $pago->id)->orderByDesc('id')->first();

        if ($pago === null || $devolucion === null) {
            return null;
        }

        $metodo = (int) $pago->payment_method_id;

        // QR y PSE no tienen por dónde en Bold: queda `manual` y se avisa al equipo.
        if ($devolucion->status !== 'pending' || $devolucion->provider_refund_id !== null || $metodo !== Payment::METODO_TARJETA) {
            if ($devolucion->status === 'pending' && $metodo !== Payment::METODO_TARJETA) {
                Log::warning('Devolución que hay que hacer A MANO en el panel de Bold', [
                    'sale_id' => $venta->id, 'payment_id' => $pago->id, 'methods_id' => $metodo, 'monto' => $devolucion->amount,
                ]);
            }

            return $devolucion->comoAntes($metodo);
        }

        $this->aBold($pago, $devolucion, $motivo, (int) $venta->id);

        return $devolucion->comoAntes($metodo);
    }

    // Una devolución de lo ya entregado; Bold no recibe monto, así que una parte va a mano.
    public function pedirABold(PaymentRefund $devolucion, string $motivo): string
    {
        $pago = $devolucion->payment;
        $metodo = (int) $pago->payment_method_id;

        if ($devolucion->status !== 'pending' || $devolucion->provider_refund_id !== null
            || $metodo !== Payment::METODO_TARJETA || $pago->provider !== PagoEnLinea::PROVEEDOR) {
            return $devolucion->comoAntes($metodo);
        }

        if ($this->esParcial($devolucion, $pago)) {
            Log::warning('Devolución PARCIAL con tarjeta: hay que hacerla A MANO en el panel de Bold', [
                'sale_id' => $pago->sale_id, 'payment_id' => $pago->id, 'refund_id' => $devolucion->id, 'monto' => $devolucion->amount,
            ]);

            return 'manual';
        }

        $this->aBold($pago, $devolucion, $motivo, (int) $pago->sale_id);

        return $devolucion->refresh()->comoAntes($metodo);
    }

    private function esParcial(PaymentRefund $devolucion, Payment $pago): bool
    {
        return round((float) $devolucion->amount, 2) < round((float) $pago->amount, 2);
    }

    // No lanza: si Bold falla, la devolución queda pendiente y el panel la reintenta.
    private function aBold(Payment $pago, PaymentRefund $devolucion, string $motivo, int $ventaId): void
    {
        $transaccion = (string) $pago->provider_payment_id;

        try {
            if ($this->sePuedeAnular($pago)) {
                $this->bold->anular($transaccion);
                $devolucion->forceFill([
                    'status' => 'succeeded',
                    'provider_refund_id' => PaymentRefund::PREFIJO_ANULACION.$transaccion,
                    'confirmed_at' => now(),
                ])->save();
                $this->cerrarSuDevolucion($devolucion);
            } else {
                $referencia = (string) PaymentIntent::whereKey($pago->payment_intent_id)->value('provider_reference');
                $respuesta = $this->bold->devolver($referencia, $transaccion, $motivo);
                $id = $respuesta['payload']['refund_id'] ?? ($respuesta['refund_id'] ?? null);
                // Solicitada, no devuelta: Bold todavía tiene que aprobarla.
                $devolucion->forceFill(['provider_refund_id' => (string) ($id ?? 'refund:'.$transaccion)])->save();
            }
        } catch (\Throwable $e) {
            // Queda `pendiente`, no `rechazada`: no sabemos que Bold dijera que no.
            Log::error('No se pudo devolver el cobro', ['sale_id' => $ventaId, 'payment_id' => $pago->id, 'error' => $e->getMessage()]);
        }
    }

    // La devolución de productos se cierra cuando su plata deja de estar en camino.
    private function cerrarSuDevolucion(PaymentRefund $devolucion): void
    {
        if ($devolucion->return_id !== null) {
            app(RegistroDeLaDevolucion::class)->cerrarSiYa((int) $devolucion->return_id);
        }
    }

    // Aviso VOID_APPROVED: con la consulta a Bold en VOIDED, la devolución apartada queda hecha.
    public function confirmarAnulacion(PaymentIntent $intento, string $estadoReal): string
    {
        $pago = Payment::where('payment_intent_id', $intento->id)->where('status', 'succeeded')->first();
        $devolucion = $pago === null ? null
            : PaymentRefund::where('payment_id', $pago->id)->where('status', 'pending')->orderByDesc('id')->first();

        if ($devolucion === null || $estadoReal !== 'VOIDED') {
            return 'sin_cambios';
        }

        $devolucion->forceFill([
            'status' => 'succeeded',
            'provider_refund_id' => $devolucion->provider_refund_id ?? PaymentRefund::PREFIJO_ANULACION.$pago->provider_payment_id,
            'confirmed_at' => now(),
        ])->save();
        $this->cerrarSuDevolucion($devolucion);

        return 'anulada';
    }

    // Panel: vuelve a pedirle a Bold la devolución atascada; la fila bloqueada evita pedirla dos veces.
    public function reintentar(PaymentRefund $devolucion, ?int $porQuien): PaymentRefund
    {
        $pago = $devolucion->payment;
        $metodo = (int) $pago->payment_method_id;

        if ($pago->provider !== PagoEnLinea::PROVEEDOR || $metodo !== Payment::METODO_TARJETA) {
            throw new DomainException('Solo la tarjeta se devuelve por Bold: QR y PSE se marcan a mano.');
        }

        if ($this->esReembolsoSolicitado($devolucion)) {
            return $this->consultar($devolucion);
        }

        // Pedirla otra vez sin monto le devolvería todo el cobro al cliente.
        if ($this->esParcial($devolucion, $pago)) {
            throw new DomainException('Es una devolución parcial: Bold no deja devolver una parte. Hazla en su panel y márcala hecha.');
        }

        return DB::transaction(function () use ($devolucion, $pago, $metodo, $porQuien) {
            $fila = PaymentRefund::whereKey($devolucion->id)->lockForUpdate()->firstOrFail();
            $venta = OrdersSales::findOrFail($pago->sale_id);

            $ultima = PaymentRefund::where('payment_id', $pago->id)->max('id');
            if ((int) $ultima !== (int) $fila->id) {
                throw new DomainException('Ese pago ya tiene una devolución más reciente.');
            }

            if ($fila->status === 'failed') {
                // `guard_payment_refund` no deja abrir otra devolución sobre una venta ya cancelada.
                if ($venta->getAttributes()['status'] === 'cancelled') {
                    throw new DomainException('Bold la rechazó y la venta está cancelada: hay que devolverla a mano.');
                }
                $fila = PaymentRefund::create([
                    'payment_id' => $pago->id, 'amount' => $fila->amount, 'status' => 'pending',
                    'idempotency_key' => 'reintento:'.$fila->id, 'reason' => $fila->reason, 'requested_by' => $porQuien,
                ]);
            } elseif ($fila->status !== 'pending' || $fila->provider_refund_id !== null) {
                throw new DomainException('Esa devolución no quedó atascada: está '.$fila->comoAntes($metodo).'.');
            }

            $this->devolver($venta, (string) $fila->reason);

            return $fila->refresh();
        });
    }

    // El reembolso que Bold está revisando: se le pregunta y se cierra cuando contesta.
    public function consultar(PaymentRefund $devolucion): PaymentRefund
    {
        $pago = $devolucion->payment;

        try {
            $estado = strtoupper((string) ($this->bold->estadoDeDevolucion((string) $pago->provider_payment_id)['status'] ?? ''));
        } catch (FalloDeLaPasarela|ConnectionException $e) {
            Log::warning('Bold no contestó por un reembolso', ['refund_id' => $devolucion->id, 'error' => $e->getMessage()]);

            return $devolucion;
        }

        $nuevo = match ($estado) {
            'APPROVED' => ['status' => 'succeeded', 'confirmed_at' => now()],
            'REJECTED', 'FAILED' => ['status' => 'failed'],
            default => null,
        };

        if ($nuevo === null) {
            return $devolucion;
        }

        return DB::transaction(function () use ($devolucion, $nuevo) {
            $fila = PaymentRefund::whereKey($devolucion->id)->lockForUpdate()->firstOrFail();

            if ($this->esReembolsoSolicitado($fila)) {
                $fila->forceFill($nuevo)->save();
                $this->cerrarSuDevolucion($fila);
            }

            return $fila;
        });
    }

    /** @return int cuántos reembolsos en curso se consultaron */
    public function consultarSolicitados(): int
    {
        $enCurso = PaymentRefund::where('status', 'pending')->whereNotNull('provider_refund_id')
            ->where('provider_refund_id', 'not like', PaymentRefund::PREFIJO_ANULACION.'%')
            ->where('provider_refund_id', 'not like', self::PREFIJO_MANUAL.'%')
            ->where('provider_refund_id', 'not like', RegistroDeLaDevolucion::POR_LA_TIENDA.'%')
            // Con el pago de una vez: con dos o más en curso se pedía uno por uno.
            ->with('payment')->orderBy('id')->limit(100)->get();

        foreach ($enCurso as $devolucion) {
            $this->consultar($devolucion);
        }

        return $enCurso->count();
    }

    private function esReembolsoSolicitado(PaymentRefund $d): bool
    {
        $id = (string) $d->provider_refund_id;

        return $d->status === 'pending' && $id !== ''
            && ! str_starts_with($id, PaymentRefund::PREFIJO_ANULACION) && ! str_starts_with($id, self::PREFIJO_MANUAL)
            && ! str_starts_with($id, RegistroDeLaDevolucion::POR_LA_TIENDA);
    }

    // QR, PSE o la tarjeta devuelta en el panel de Bold: el equipo la da por hecha con su soporte.
    public function marcarHecha(PaymentRefund $devolucion, string $referencia): PaymentRefund
    {
        return DB::transaction(function () use ($devolucion, $referencia) {
            $fila = PaymentRefund::whereKey($devolucion->id)->lockForUpdate()->firstOrFail();

            if ($fila->status !== 'pending' || $fila->provider_refund_id !== null) {
                throw new DomainException('Solo se marca a mano una devolución pendiente que no pasó por Bold.');
            }

            // Sin columna para el soporte: va en `provider_refund_id` con prefijo, como la anulación.
            $fila->forceFill([
                'status' => 'succeeded',
                'provider_refund_id' => self::PREFIJO_MANUAL.$referencia,
                'confirmed_at' => now(),
            ])->save();
            $this->cerrarSuDevolucion($fila);

            return $fila;
        });
    }

    private function sePuedeAnular(Payment $pago): bool
    {
        $cobrado = $pago->paid_at ?? $pago->created_at;

        return $cobrado !== null && $cobrado->isSameDay(now()) && now()->hour < self::HORA_LIMITE_PARA_ANULAR;
    }

    // «Se anuló» y «lo estamos gestionando» son esperas distintas: el texto lo dice.
    public static function queDecirle(?string $estado, float $monto): ?string
    {
        $plata = '$'.number_format($monto, 0, ',', '.');

        return match ($estado) {
            'anulada' => "Anulamos el cobro de {$plata}. No te van a cobrar nada.",
            'solicitada' => "Pedimos la devolución de {$plata}. Tu banco puede tardar unos días hábiles en reflejarla.",
            'devuelta' => "Te devolvimos {$plata}.",
            'manual', 'pendiente' => "Vamos a devolverte {$plata}. Te escribimos en cuanto esté hecho.",
            default => null,
        };
    }
}
