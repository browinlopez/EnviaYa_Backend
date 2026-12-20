<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Services\Inventario\SinExistencias;
use App\Support\ComisionDeBold;
use App\Support\Moneda;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// ADR-006 hecho 17: lo que Bold cobró sin pedido se devuelve, se asigna o se descarta.
class CobroSinPedido
{
    // Pasada esta hora Bold ya no anula: toca reembolso.
    private const HORA_LIMITE_PARA_ANULAR = 21;

    // `action` de la tabla, con las palabras que ve el panel.
    public const ACCIONES = ['refund' => 'devuelto', 'assign' => 'asignado', 'dismiss' => 'descartado'];

    public function __construct(
        private readonly BoldService $bold,
        private readonly ExistenciasDelPedido $existencias,
    ) {}

    /** @return array<string, mixed> */
    public function devolver(int $pagoId, int $porQuien, ?string $nota): array
    {
        return DB::transaction(function () use ($pagoId, $porQuien, $nota) {
            [$pago, $hecha, $evento, $cobro] = $this->pendiente($pagoId, 'refund');

            if ($hecha !== null) {
                return $this->comoQuedo($hecha);
            }

            if ((int) $pago->payment_method_id !== Payment::METODO_TARJETA || $cobro['transaccion'] === null) {
                throw new DomainException('Bold solo devuelve tarjeta. Devuélvelo desde el panel de Bold y usa «Descartar» con la nota.');
            }

            $motivo = 'Cobro sin pedido: '.($nota ?: 'devuelto desde el panel');

            try {
                if ($this->sePuedeAnular($evento->received_at)) {
                    $this->bold->anular($cobro['transaccion']);
                    [$estado, $idBold] = ['voided', 'void:'.$cobro['transaccion']];
                } else {
                    $referencia = (string) PaymentIntent::whereKey($pago->payment_intent_id)->value('provider_reference');
                    $respuesta = $this->bold->devolver($referencia, $cobro['transaccion'], $motivo);
                    $idBold = (string) ($respuesta['payload']['refund_id'] ?? ($respuesta['refund_id'] ?? 'refund:'.$cobro['transaccion']));
                    $estado = 'requested';
                }
            } catch (\Throwable $e) {
                Log::error('No se pudo devolver un cobro sin pedido', ['payment_id' => $pago->id, 'error' => $e->getMessage()]);

                throw new DomainException('Bold no confirmó la devolución. Intenta otra vez en unos minutos.');
            }

            return $this->comoQuedo($this->anotar($pago, $evento->id, 'refund', $cobro, $porQuien, $nota, [
                'refund_status' => $estado, 'provider_refund_id' => $idBold,
            ]));
        });
    }

    /** @return array<string, mixed> */
    public function asignar(int $pagoId, ?int $ventaId, int $porQuien, ?string $nota): array
    {
        $nuevo = null;
        $resultado = DB::transaction(function () use ($pagoId, $ventaId, $porQuien, $nota, &$nuevo) {
            [$pago, $hecha, $evento, $cobro] = $this->pendiente($pagoId, 'assign');

            if ($hecha !== null) {
                return $this->comoQuedo($hecha);
            }

            $origen = OrdersSales::findOrFail($pago->sale_id);
            $destino = OrdersSales::whereKey($ventaId ?? $origen->id)->lockForUpdate()->first()
                ?? throw new DomainException('Ese pedido no existe.');
            $this->exigirQueCuadre($cobro, $origen, $destino);

            try {
                // Lo apartado se soltó al vencer el cobro: se aparta otra vez antes de mostrarlo.
                $this->existencias->descontar($destino);
            } catch (SinExistencias) {
                throw new DomainException('No se puede asignar: la tienda ya no tiene existencias para ese pedido. Devuélvelo.');
            }

            $asignado = $this->capturarEn($destino, $pago, $cobro);
            $destino->forceFill(['status' => 'pending'])->save();
            $nuevo = $destino;

            return $this->comoQuedo($this->anotar($pago, $evento->id, 'assign', $cobro, $porQuien, $nota, [
                'assigned_payment_id' => $asignado->id,
            ]));
        });

        // Después del commit, como `ConfirmacionDePago::anunciar`: perder el aviso solo lo demora.
        if ($nuevo instanceof OrdersSales) {
            try {
                AvisoDePedidoNuevo::anunciar($nuevo);
                AvisoDelCobro::confirmado($nuevo);
            } catch (\Throwable $e) {
                Log::warning('No se pudo anunciar el pedido asignado', ['sale_id' => $nuevo->id, 'error' => $e->getMessage()]);
            }
        }

        return $resultado;
    }

    /** @return array<string, mixed> */
    public function descartar(int $pagoId, int $porQuien, string $nota): array
    {
        return DB::transaction(function () use ($pagoId, $porQuien, $nota) {
            [$pago, $hecha, $evento, $cobro] = $this->pendiente($pagoId, 'dismiss');

            return $this->comoQuedo($hecha ?? $this->anotar($pago, $evento->id, 'dismiss', $cobro, $porQuien, $nota));
        });
    }

    // El intento bloqueado: el mismo botón dos veces devuelve lo de la primera y otro botón choca.
    /** @return array{0: Payment, 1: object|null, 2: object, 3: array{monto: float, moneda: string, transaccion: string|null}} */
    private function pendiente(int $pagoId, string $accion): array
    {
        $pago = Payment::find($pagoId) ?? throw new DomainException('El pago no existe.');
        $intento = $pago->payment_intent_id !== null
            ? PaymentIntent::whereKey($pago->payment_intent_id)->lockForUpdate()->first() : null;
        $evento = $intento === null ? null : DB::table('payment_events')->where('payment_intent_id', $intento->id)
            ->where('processing_error', 'like', ConfirmacionDePago::MARCA_SIN_CAPTURAR.'%')
            ->orderByRaw("notification_id LIKE 'sin-captura:%' DESC")->orderByDesc('id')->first();

        if ($intento === null || $evento === null || $pago->status === 'succeeded') {
            throw new DomainException('Este pago no es un cobro sin pedido.');
        }

        $hecha = DB::table('unmatched_capture_resolutions')->where('payment_intent_id', $intento->id)->first();

        if ($hecha !== null && $hecha->action !== $accion) {
            throw new DomainException('Este cobro ya se resolvió como «'.self::ACCIONES[$hecha->action].'».');
        }

        return [$pago, $hecha, $evento, $this->cobro($evento, $intento)];
    }

    // Lo que Bold dijo que cobró; sin monto en la consulta vale el del intento.
    /** @return array{monto: float, moneda: string, transaccion: string|null} */
    private function cobro(object $evento, PaymentIntent $intento): array
    {
        $consulta = json_decode((string) $evento->payload, true);
        $consulta = is_array($consulta) ? $consulta : [];
        $monto = $consulta['amount']['total_amount'] ?? ($consulta['amount']['total'] ?? null);
        $transaccion = $consulta['transaction_id'] ?? ($consulta['subject'] ?? PaymentTransaction::where('payment_intent_id', $intento->id)
            ->whereNotNull('provider_transaction_id')->orderByDesc('id')->value('provider_transaction_id'));

        return [
            'monto' => round(is_numeric($monto) ? (float) $monto : (float) $intento->amount, 2),
            'moneda' => Moneda::codigo((string) ($consulta['amount']['currency'] ?? $intento->currency)),
            'transaccion' => $transaccion !== null && $transaccion !== '' ? (string) $transaccion : null,
        ];
    }

    // Seguro solo con el mismo comprador, tienda y monto, y sin otro cobro en curso.
    /** @param array{monto: float, moneda: string, transaccion: string|null} $cobro */
    private function exigirQueCuadre(array $cobro, OrdersSales $origen, OrdersSales $destino): void
    {
        $motivo = match (true) {
            (int) $destino->buyer_id !== (int) $origen->buyer_id => 'el pedido es de otro comprador',
            (int) $destino->business_id !== (int) $origen->business_id => 'el pedido es de otra tienda',
            $destino->status === 'cancelled' => 'el pedido está cancelado',
            $destino->status !== 'draft' || $destino->channel === 'pos' => 'el pedido no está esperando este cobro',
            $cobro['transaccion'] === null => 'Bold no dio el número de la transacción',
            $cobro['monto'] !== round((float) $destino->total, 2) || $cobro['moneda'] !== Moneda::codigo((string) $destino->currency) => 'el monto no es el del pedido',
            Payment::where('sale_id', $destino->id)->whereIn('status', ['pending', 'succeeded'])->exists() => 'el pedido tiene otro cobro',
            default => null,
        };

        if ($motivo !== null) {
            throw new DomainException("No se puede asignar: {$motivo}. Devuélvelo o descártalo.");
        }
    }

    // Intento, transacción y pago nuevos ya cobrados: los del cobro vencido son historia y no se tocan.
    /** @param array{monto: float, moneda: string, transaccion: string|null} $cobro */
    private function capturarEn(OrdersSales $venta, Payment $original, array $cobro): Payment
    {
        $anterior = PaymentIntent::findOrFail($original->payment_intent_id);
        $intento = PaymentIntent::create([
            'sale_id' => $venta->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'provider_reference' => $anterior->provider_reference.'-asignado',
            'amount' => $cobro['monto'],
            'currency' => $cobro['moneda'],
            'status' => 'succeeded',
            'payload' => ['asignado_de' => $anterior->id, 'reference_id' => $anterior->provider_reference],
        ]);
        $transaccion = PaymentTransaction::create([
            'payment_intent_id' => $intento->id,
            'sale_id' => $venta->id,
            'currency' => $cobro['moneda'],
            'provider_transaction_id' => $cobro['transaccion'],
            'method' => (string) (PaymentTransaction::where('payment_intent_id', $anterior->id)->orderByDesc('id')->value('method') ?? 'CARD'),
            'status' => 'succeeded',
            'amount' => $cobro['monto'],
        ]);
        $repetida = Payment::where('provider', PagoEnLinea::PROVEEDOR)->where('provider_payment_id', $cobro['transaccion'])->exists();

        return Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => $original->payment_method_id,
            'payment_form_id' => $original->payment_form_id,
            'payment_intent_id' => $intento->id,
            'payment_transaction_id' => $transaccion->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'provider_payment_id' => $repetida ? null : $cobro['transaccion'],
            'amount' => $cobro['monto'],
            'currency' => $cobro['moneda'],
            'status' => 'succeeded',
            'paid_at' => now(),
            'gateway_fee' => ComisionDeBold::estimar((int) $original->payment_method_id, $cobro['monto']),
            'idempotency_key' => 'asignado:'.$anterior->id,
        ]);
    }

    /**
     * @param  array{monto: float, moneda: string, transaccion: string|null}  $cobro
     * @param  array<string, mixed>  $extra
     */
    private function anotar(Payment $pago, int $eventoId, string $accion, array $cobro, int $porQuien, ?string $nota, array $extra = []): object
    {
        $id = DB::table('unmatched_capture_resolutions')->insertGetId($extra + [
            'payment_intent_id' => $pago->payment_intent_id,
            'payment_event_id' => $eventoId,
            'action' => $accion,
            'amount' => $cobro['monto'],
            'provider_transaction_id' => $cobro['transaccion'],
            'note' => $nota !== null ? mb_substr($nota, 0, 500) : null,
            'resolved_by' => $porQuien,
        ]);

        // El cuadre con Bold que lo encontró queda resuelto con la misma nota (ADR-009 hecho 42).
        CuadreConBold::resolverPorElPago((int) $pago->id, $porQuien, 'Cobro sin pedido '.self::ACCIONES[$accion]
            .($nota ? ': '.$nota : ''));

        return DB::table('unmatched_capture_resolutions')->where('id', $id)->first();
    }

    /** @return array<string, mixed> */
    private function comoQuedo(object $hecha): array
    {
        return array_filter([
            'resolucion' => self::ACCIONES[$hecha->action],
            'refund_status' => match ($hecha->refund_status) {
                'voided' => 'anulada', 'requested' => 'solicitada', default => null,
            },
            'order_id' => $hecha->assigned_payment_id !== null
                ? (int) Payment::whereKey($hecha->assigned_payment_id)->value('sale_id') : null,
            'resuelto_at' => $hecha->resolved_at,
        ], fn ($v) => $v !== null);
    }

    // El mismo día del cobro y antes de las 9 p. m.
    private function sePuedeAnular(mixed $cobradoEl): bool
    {
        $cobrado = Carbon::parse($cobradoEl);

        return $cobrado->isSameDay(now()) && now()->hour < self::HORA_LIMITE_PARA_ANULAR;
    }
}
