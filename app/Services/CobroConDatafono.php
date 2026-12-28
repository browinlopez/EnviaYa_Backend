<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\DatafonoPorEscoger;
use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\OrdersSales;
use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Models\Payment\PaymentTransaction;
use App\Services\Devoluciones\SaldoAFavor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

// El cobro va al datáfono Bold del domiciliario: con QR, o con tarjeta si el cliente la pide.
class CobroConDatafono
{
    public const PREFIJO = 'DAT-';

    // El del pedido y el del mostrador: los dos solo se confirman por el aviso firmado.
    public static function esDelDatafono(?string $referencia): bool
    {
        return $referencia !== null && (str_starts_with($referencia, self::PREFIJO)
            || str_starts_with($referencia, CobroDeMostradorConDatafono::PREFIJO));
    }

    // Bold pide no abusar de la consulta de respaldo: pasado un rato y una vez por ventana.
    private const ESPERA_PARA_CONSULTAR = 20;

    private const VENTANA_DE_CONSULTA = 15;

    public function __construct(
        private readonly BoldDatafono $bold,
        private readonly ConfirmacionDePago $confirmacion,
        private readonly AvisoDelDatafono $avisos,
    ) {}

    // Los del domiciliario de la entrega viva; sin domiciliario (recoger en tienda), los de la tienda.
    /** @return Collection<int, BoldTerminal> */
    public function datafonosPara(OrdersSales $venta): Collection
    {
        $domiciliario = $this->domiciliarioVivo($venta);
        $consulta = BoldTerminal::where('business_id', $venta->business_id)->orderBy('id');

        if ($domiciliario !== null) {
            $consulta->whereHas('domiciliarios', fn ($q) => $q->where('couriers.id', $domiciliario));
        }

        return $consulta->get();
    }

    public function cobrar(OrdersSales $venta, ?int $datafonoId = null, string $medio = 'qr'): Payment
    {
        $this->exigirCobrable($venta);

        $vivo = $this->cobroVivo($venta);
        if ($vivo !== null) {
            return $vivo;
        }

        $datafono = $this->escoger($venta, $datafonoId);
        $anterior = Payment::where('sale_id', $venta->id)->where('status', 'pending')->whereNull('payment_intent_id')
            ->whereIn('payment_method_id', PagoEnLinea::CONTRA_ENTREGA)->orderByDesc('id')->first();

        if ($anterior === null) {
            throw new RuntimeException('Este pedido no tiene un cobro pendiente.');
        }

        // Bold cobra pesos enteros y la captura compara exacto: un total con centavos no se cobra.
        if (round((float) $venta->total) !== round((float) $venta->total, 2)) {
            throw new RuntimeException('El total del pedido tiene centavos y no se puede cobrar con el datáfono.');
        }

        $pago = DB::transaction(fn () => $this->preparar($venta, $anterior, $datafono, $medio));
        $referencia = (string) $pago->intent?->provider_reference;

        try {
            $integracion = $this->bold->cobrar($datafono->model, $datafono->serial, $referencia,
                (int) round((float) $venta->total), "Pedido #{$venta->id}", $medio);
        } catch (\Throwable $e) {
            // Bold no recibió el cobro: el pedido vuelve a como estaba para que la entrega no se trabe.
            $this->soltar($venta, $pago);

            throw $e;
        }

        PaymentIntent::whereKey($pago->payment_intent_id)->update([
            'status' => 'active', 'response' => json_encode(['integration_id' => $integracion]),
        ]);
        CobroEnLaPuertaConQr::avisarAlTablero($venta);

        return $pago->fresh() ?? $pago;
    }

    // Para cuando el aviso de Bold no llega o tarda: quien cobra consulta la pantalla.
    public function consultar(OrdersSales $venta): ?Payment
    {
        $pago = Payment::where('sale_id', $venta->id)->where('payment_method_id', PagoEnLinea::DATAFONO)
            ->whereNotNull('payment_intent_id')->orderByDesc('id')->first();

        if ($pago === null) {
            return null;
        }

        $intento = PaymentIntent::find($pago->payment_intent_id);
        $yaEspero = $pago->created_at !== null && $pago->created_at->lt(now()->subSeconds(self::ESPERA_PARA_CONSULTAR));

        if ($pago->status === 'pending' && $intento !== null && $yaEspero
            && Cache::add('datafono:consulta:'.$intento->id, true, self::VENTANA_DE_CONSULTA)) {
            try {
                $final = collect($this->bold->consultar((string) $intento->provider_reference))
                    ->first(fn (array $a) => in_array($a['type'] ?? null, ['SALE_APPROVED', 'SALE_REJECTED'], true));
                if ($final !== null) {
                    $this->aplicarAviso($intento, $final);
                }
            } catch (FalloDeLaPasarela $e) {
                Log::warning('Bold no pudo informar del cobro con datáfono', ['venta' => $venta->id, 'codigo' => $e->codigo()]);
            }
        }

        return $pago->fresh();
    }

    // El cliente no pudo pagar en el datáfono: se anula aquí y se cobra en efectivo.
    public function volverAEfectivo(OrdersSales $venta): Payment
    {
        $efectivo = DB::transaction(function () use ($venta) {
            if (Payment::where('sale_id', $venta->id)->where('status', 'succeeded')->exists()) {
                throw new RuntimeException('Este pedido ya está pagado.');
            }

            $this->cancelarLoDelDatafono($venta);

            return CobroEnLaPuertaConQr::efectivoPendiente($venta);
        });

        CobroEnLaPuertaConQr::avisarAlTablero($venta);

        return $efectivo;
    }

    // Lo que dice el aviso firmado de Bold, como si fuera su consulta: se confirma como siempre.
    /** @param array<string, mixed> $aviso */
    public function aplicarAviso(PaymentIntent $intento, array $aviso): string
    {
        $consulta = self::consultaDesdeAviso($aviso);

        if ($consulta === null) {
            return ConfirmacionDePago::EN_CURSO;
        }

        $estado = $consulta['status'];

        if ($estado === 'APPROVED') {
            $intento = DB::transaction(fn () => $this->rescatar($intento, $consulta)) ?? $intento;
        }

        $antes = Payment::where('payment_intent_id', $intento->id)->value('status');
        $resultado = $this->confirmacion->aplicar($intento, $consulta, false);

        // Solo el cambio de verdad avisa: un aviso repetido no le suena dos veces al domiciliario.
        if ($antes === 'pending' && in_array($resultado, [ConfirmacionDePago::COBRADO, ConfirmacionDePago::RECHAZADO], true)) {
            $this->avisos->alDomiciliario($intento, $resultado === ConfirmacionDePago::COBRADO);
        }

        return $resultado;
    }

    // El aviso del datáfono con la forma de la consulta a Bold; null si no es aprobado ni rechazado.
    /**
     * @param  array<string, mixed>  $aviso
     * @return array<string, mixed>|null
     */
    public static function consultaDesdeAviso(array $aviso): ?array
    {
        $datos = is_array($aviso['data'] ?? null) ? $aviso['data'] : [];
        $estado = match ($aviso['type'] ?? null) {
            'SALE_APPROVED' => 'APPROVED',
            'SALE_REJECTED' => 'REJECTED',
            default => null,
        };

        if ($estado === null) {
            return null;
        }

        $idBold = isset($datos['payment_id']) && is_scalar($datos['payment_id']) ? (string) $datos['payment_id'] : '';

        return array_filter([
            'status' => $estado,
            'transaction_id' => $idBold !== '' ? $idBold : null,
            'amount' => ['total_amount' => $datos['amount']['total'] ?? null, 'currency' => $datos['amount']['currency'] ?? null],
            'payment_method' => $datos['payment_method'] ?? null,
        ], fn ($v) => $v !== null);
    }

    // Se volvió a efectivo y el cliente igual pagó en el datáfono: la plata entró y el pago vale.
    /** @param array<string, mixed> $consulta */
    private function rescatar(PaymentIntent $intento, array $consulta): ?PaymentIntent
    {
        $pago = Payment::where('payment_intent_id', $intento->id)->lockForUpdate()->first();
        $venta = $pago === null ? null : OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->first();
        $monto = $consulta['amount']['total_amount'] ?? null;

        if ($pago?->status !== 'cancelled' || $venta?->status !== 'confirmed' || ! is_numeric($monto)
            || round((float) $monto, 2) !== round((float) $pago->amount, 2)
            || Payment::where('sale_id', $venta->id)->where('status', 'succeeded')->exists()) {
            return null;
        }

        DB::table('payments')->where('sale_id', $venta->id)->where('status', 'pending')->update(['status' => 'cancelled']);
        $nuevo = PaymentIntent::create([
            'sale_id' => $venta->id, 'provider' => PagoEnLinea::PROVEEDOR, 'provider_reference' => $intento->provider_reference.'-tarde',
            'amount' => $pago->amount, 'currency' => $pago->currency, 'status' => 'active',
            'payload' => [...(array) $intento->payload, 'rescatado_de' => $intento->id],
        ]);
        PaymentTransaction::create([
            'payment_intent_id' => $nuevo->id, 'sale_id' => $venta->id, 'currency' => $nuevo->currency,
            'method' => 'DATAFONO', 'status' => 'pending', 'amount' => $pago->amount,
        ]);
        Payment::create([
            'sale_id' => $venta->id, 'business_id' => $venta->business_id, 'payment_method_id' => PagoEnLinea::DATAFONO,
            'payment_intent_id' => $nuevo->id, 'provider' => PagoEnLinea::PROVEEDOR, 'amount' => $pago->amount,
            'currency' => $pago->currency, 'status' => 'pending', 'idempotency_key' => 'datafono:'.$venta->id.':'.$nuevo->id,
        ]);

        return $nuevo;
    }

    // El que se queda: el rechazo vuelve el pedido al cobro de antes (efectivo o datáfono por cobrar).
    public static function reponerTrasRechazo(OrdersSales $venta, PaymentIntent $intento): void
    {
        if ((($intento->payload ?? [])['antes'] ?? null) !== 'datafono') {
            CobroEnLaPuertaConQr::efectivoPendiente($venta);

            return;
        }

        self::datafonoPorCobrar($venta);
    }

    private function exigirCobrable(OrdersSales $venta): void
    {
        if (in_array($venta->status, ['draft', 'pending'], true)) {
            throw new RuntimeException('El pedido todavía puede cambiar: cóbralo cuando salga a entregar.');
        }

        if ($venta->status !== 'confirmed') {
            throw new RuntimeException('Este pedido ya no se puede cobrar.');
        }

        if (SaldoAFavor::pagoEnParte((int) $venta->id)) {
            throw new RuntimeException(SaldoAFavor::SOLO_EFECTIVO);
        }

        if (Payment::where('sale_id', $venta->id)->where('status', 'succeeded')->exists()) {
            throw new RuntimeException('Este pedido ya está pagado.');
        }
    }

    private function escoger(OrdersSales $venta, ?int $datafonoId): BoldTerminal
    {
        $lista = $this->datafonosPara($venta);

        if ($datafonoId !== null) {
            return $lista->firstWhere('id', $datafonoId)
                ?? throw new RuntimeException('Ese datáfono no lo lleva el domiciliario de este pedido.');
        }

        return match ($lista->count()) {
            0 => throw new RuntimeException($this->domiciliarioVivo($venta) !== null
                ? 'El domiciliario de este pedido no lleva datáfono.' : 'Esta tienda no tiene datáfonos guardados.'),
            1 => $lista->first(),
            default => throw new DatafonoPorEscoger('Escoge con qué datáfono cobrar.'),
        };
    }

    private function preparar(OrdersSales $venta, Payment $anterior, BoldTerminal $datafono, string $medio): Payment
    {
        $soltado = Payment::whereKey($anterior->id)->where('status', 'pending')->update(['status' => 'cancelled']);
        if ($soltado === 0) {
            throw new RuntimeException('El cobro de este pedido cambió. Vuelve a intentarlo.');
        }

        // Bold pide una referencia única por cobro: el primero es DAT-{pedido}, un reenvío lleva su número.
        $enviados = PaymentIntent::where('sale_id', $venta->id)->where('provider_reference', 'like', self::PREFIJO.'%')->count();
        $referencia = self::PREFIJO.$venta->id.($enviados > 0 ? '-'.($enviados + 1) : '');

        $intento = PaymentIntent::create([
            'sale_id' => $venta->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'provider_reference' => $referencia,
            'amount' => $venta->total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'pending',
            'payload' => [
                'reference' => $referencia,
                'antes' => (int) $anterior->payment_method_id === PagoEnLinea::DATAFONO ? 'datafono' : 'efectivo',
                'datafono' => $datafono->forma(),
                'medio' => $medio,
            ],
        ]);

        PaymentTransaction::create([
            'payment_intent_id' => $intento->id,
            'sale_id' => $venta->id,
            'currency' => $intento->currency,
            'method' => 'DATAFONO',
            'status' => 'pending',
            'amount' => $venta->total,
        ]);

        return Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => PagoEnLinea::DATAFONO,
            'payment_intent_id' => $intento->id,
            'provider' => PagoEnLinea::PROVEEDOR,
            'amount' => $venta->total,
            'currency' => $intento->currency,
            'status' => 'pending',
            'idempotency_key' => 'datafono:'.$venta->id.':'.$intento->id,
        ])->setRelation('intent', $intento);
    }

    private function soltar(OrdersSales $venta, Payment $pago): void
    {
        $intento = PaymentIntent::find($pago->payment_intent_id);

        DB::transaction(function () use ($venta, $intento) {
            $this->cancelarLoDelDatafono($venta);
            if ($intento !== null) {
                self::reponerTrasRechazo($venta, $intento);
            }
        });
    }

    private function cancelarLoDelDatafono(OrdersSales $venta): void
    {
        $intentos = PaymentIntent::where('sale_id', $venta->id)->where('provider_reference', 'like', self::PREFIJO.'%')->pluck('id');

        DB::table('payments')->where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', PagoEnLinea::DATAFONO)->update(['status' => 'cancelled']);
        DB::table('payment_transactions')->whereIn('payment_intent_id', $intentos)->where('status', 'pending')
            ->update(['status' => 'cancelled']);
        DB::table('payment_intents')->whereIn('id', $intentos)->whereIn('status', ['pending', 'active'])
            ->update(['status' => 'cancelled']);
    }

    private static function datafonoPorCobrar(OrdersSales $venta): Payment
    {
        $pendiente = Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', PagoEnLinea::DATAFONO)->whereNull('payment_intent_id')->first();

        return $pendiente ?? Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => PagoEnLinea::DATAFONO,
            'amount' => $venta->total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'pending',
            'idempotency_key' => 'datafono-por-cobrar:'.$venta->id.':'.Str::ulid(),
        ]);
    }

    private function cobroVivo(OrdersSales $venta): ?Payment
    {
        return Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', PagoEnLinea::DATAFONO)->whereNotNull('payment_intent_id')->orderByDesc('id')->first();
    }

    private function domiciliarioVivo(OrdersSales $venta): ?int
    {
        $id = DB::table('delivery_assignments')->where('sale_id', $venta->id)->whereNull('ended_at')
            ->orderByDesc('id')->value('courier_id');

        return $id === null ? null : (int) $id;
    }
}
