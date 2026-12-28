<?php

declare(strict_types=1);

namespace App\Services;

use App\Events\OrderStatusUpdated;
use App\Events\PaymentStatusUpdated;
use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Services\Devoluciones\SaldoAFavor;
use App\Support\CorreoParaBold;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

// El cliente prefiere QR en la puerta: el efectivo pendiente se cambia por un cobro de Bold.
class CobroEnLaPuertaConQr
{
    public const PREFIJO = 'DOM-';

    private const EFECTIVO = 1;

    public function __construct(
        private readonly PagoEnLinea $pasarela,
        private readonly BoldService $bold,
        private readonly ConfirmacionDePago $confirmacion,
    ) {}

    // El domiciliario con la entrega viva de ese pedido, y nadie más.
    public function esSuyo(OrdersSales $venta, int $userId): bool
    {
        return DB::table('delivery_assignments as a')
            ->join('couriers as c', 'c.id', '=', 'a.courier_id')
            ->where('a.sale_id', $venta->id)->whereNull('a.ended_at')->where('c.user_id', $userId)
            ->exists();
    }

    public function cobrar(OrdersSales $venta): Payment
    {
        if ($venta->status !== 'confirmed') {
            throw new RuntimeException('Este pedido ya no se puede cobrar.');
        }

        if (SaldoAFavor::pagoEnParte((int) $venta->id)) {
            throw new RuntimeException(SaldoAFavor::SOLO_EFECTIVO);
        }

        $vivo = $this->qrVivo($venta);
        if ($vivo !== null) {
            return $vivo;
        }

        $efectivo = Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', self::EFECTIVO)->orderByDesc('id')->first();

        if ($efectivo === null) {
            throw new RuntimeException('Este pedido no tiene un cobro en efectivo pendiente.');
        }

        $venta->loadMissing('buyer.user', 'business');
        $usuario = $venta->buyer?->user;
        $telefono = $usuario->phone ?? '3000000000';
        $direccion = [
            'street1' => $venta->business->address ?? 'Calle 1', 'street2' => '', 'city' => 'Barranquilla',
            'zip_code' => '080001', 'province' => 'Atlántico', 'country' => 'CO', 'phone' => $telefono,
        ];
        $cliente = ['name' => $usuario->name ?? 'Cliente', 'phone' => $telefono, 'email' => CorreoParaBold::valido($usuario->email ?? null) ? $usuario->email : CorreoParaBold::DE_RESPALDO];

        // El efectivo se suelta antes de abrir el QR: nunca quedan dos cobros vivos para un pedido.
        DB::transaction(fn () => Payment::whereKey($efectivo->id)->where('status', 'pending')->update(['status' => 'cancelled']));

        try {
            $pago = $this->pasarela->abrir(
                $venta,
                self::PREFIJO,
                "Pago pedido #{$venta->id}",
                PagoEnLinea::QR,
                $cliente + ['billing_address' => $direccion],
                $cliente + ['person_type' => 'NATURAL_PERSON', 'document_type' => 'CEDULA', 'document_number' => '1234567890',
                    'billing_address' => $direccion],
                ['name' => 'QR', 'qr_format' => 'BOLD_BASE64'],
                ['key' => 'pago_en_puerta', 'value' => self::PREFIJO.$venta->id],
            );
        } catch (\Throwable $e) {
            // Bold no abrió el QR: el pedido vuelve a efectivo para que la entrega no se trabe.
            $this->volverAEfectivo($venta);

            throw $e;
        }

        if ($pago->qr_payload === null) {
            $this->volverAEfectivo($venta);

            throw new RuntimeException('Bold no devolvió el código QR.');
        }

        return $pago;
    }

    // Para cuando el aviso de Bold no llega o tarda: la pantalla del domiciliario consulta.
    public function consultar(OrdersSales $venta): ?Payment
    {
        $pago = Payment::where('sale_id', $venta->id)->where('payment_method_id', PagoEnLinea::QR)
            ->orderByDesc('id')->first();

        if ($pago === null) {
            return null;
        }

        if ($pago->status === 'pending' && $pago->payment_intent_id !== null) {
            $intento = PaymentIntent::find($pago->payment_intent_id);
            try {
                $this->confirmacion->aplicar($intento, $this->bold->checkPayment((string) $intento->provider_reference));
            } catch (FalloDeLaPasarela $e) {
                Log::warning('Bold no pudo informar del cobro en la puerta', ['venta' => $venta->id, 'codigo' => $e->codigo()]);
            }
        }

        return $pago->fresh();
    }

    // El cliente no pudo pagar con QR: se anula y el pedido se cobra en efectivo como estaba.
    public function volverAEfectivo(OrdersSales $venta): Payment
    {
        $efectivo = DB::transaction(function () use ($venta) {
            $pagado = Payment::where('sale_id', $venta->id)->where('status', 'succeeded')->exists();
            if ($pagado) {
                throw new RuntimeException('Este pedido ya está pagado.');
            }

            DB::table('payments')->where('sale_id', $venta->id)->where('status', 'pending')
                ->where('payment_method_id', PagoEnLinea::QR)->update(['status' => 'cancelled']);
            DB::table('payment_transactions')->where('sale_id', $venta->id)->where('status', 'pending')
                ->update(['status' => 'cancelled']);
            DB::table('payment_intents')->where('sale_id', $venta->id)->whereIn('status', ['pending', 'active'])
                ->update(['status' => 'cancelled']);

            return self::efectivoPendiente($venta);
        });

        self::avisarAlTablero($venta);

        return $efectivo;
    }

    // El QR venció y Bold no lo da por pagado: se cierra con el pago bloqueado, así un aviso que entre a la vez no se pierde.
    public function cerrarVencido(Payment $qr): bool
    {
        $venta = DB::transaction(function () use ($qr) {
            $pago = Payment::whereKey($qr->id)->lockForUpdate()->first();
            if ($pago === null || $pago->status !== 'pending') {
                return null;
            }

            $venta = OrdersSales::whereKey($pago->sale_id)->lockForUpdate()->first();
            if ($venta === null || $venta->status !== 'confirmed') {
                return null;
            }

            $pago->forceFill(['status' => 'failed'])->save();
            DB::table('payment_transactions')->where('payment_intent_id', $pago->payment_intent_id)->where('status', 'pending')
                ->update(['status' => 'failed']);
            DB::table('payment_intents')->where('id', $pago->payment_intent_id)->whereIn('status', ['pending', 'active'])
                ->update(['status' => 'expired']);
            self::efectivoPendiente($venta);

            return $venta;
        });

        if ($venta === null) {
            return false;
        }

        self::avisarAlTablero($venta);
        try {
            PaymentStatusUpdated::dispatch($qr->fresh() ?? $qr);
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar el QR vencido', ['sale_id' => $venta->id, 'error' => $e->getMessage()]);
        }

        return true;
    }

    // El efectivo por cobrar de la venta; vuelve con el «paga con» que había dicho el cliente.
    public static function efectivoPendiente(OrdersSales $venta): Payment
    {
        $pendiente = Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', self::EFECTIVO)->first();

        if ($pendiente !== null) {
            return $pendiente;
        }

        $antes = Payment::where('sale_id', $venta->id)->where('payment_method_id', self::EFECTIVO)
            ->orderByDesc('id')->value('cash_tendered');

        return Payment::create([
            'sale_id' => $venta->id,
            'business_id' => $venta->business_id,
            'payment_method_id' => self::EFECTIVO,
            'amount' => $venta->total,
            'currency' => $venta->currency ?? 'COP',
            'status' => 'pending',
            'cash_tendered' => $antes,
            // Con la hora a secas, volver dos veces a efectivo en el mismo segundo chocaba en la base.
            'idempotency_key' => 'efectivo-puerta:'.$venta->id.':'.Str::ulid(),
        ]);
    }

    // La forma de pago cambió: la tarjeta de Pedidos y Efectivo de la tienda se ponen al día solas.
    public static function avisarAlTablero(OrdersSales $venta): void
    {
        try {
            OrderStatusUpdated::dispatch($venta->fresh() ?? $venta);
        } catch (\Throwable $e) {
            Log::warning('No se pudo avisar el cambio de la forma de pago', ['sale_id' => $venta->id, 'error' => $e->getMessage()]);
        }
    }

    private function qrVivo(OrdersSales $venta): ?Payment
    {
        $pago = Payment::where('sale_id', $venta->id)->where('status', 'pending')
            ->where('payment_method_id', PagoEnLinea::QR)->orderByDesc('id')->first();

        return $pago?->qr_payload !== null ? $pago : null;
    }
}
