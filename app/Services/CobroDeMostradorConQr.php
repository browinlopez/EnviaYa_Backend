<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FalloDeLaPasarela;
use App\Models\Order\OrdersSales;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

// El QR del mostrador por Bold: la venta `pos` espera abierta y se cierra cuando Bold confirma.
class CobroDeMostradorConQr
{
    public const PREFIJO = 'MOS-';

    public function __construct(
        private readonly PagoEnLinea $pasarela,
        private readonly BoldService $bold,
        private readonly ConfirmacionDePago $confirmacion,
    ) {}

    public static function esDeMostrador(?string $referencia): bool
    {
        return $referencia !== null && str_starts_with($referencia, self::PREFIJO);
    }

    // En el mostrador no se sabe quién escanea: el pagador es la tienda y el banco pone al de verdad.
    public function cobrar(OrdersSales $venta): Payment
    {
        $negocio = $venta->business()->with('owners.user')->first();
        $dueno = $negocio?->owners->first()?->user;
        $telefono = $dueno->phone ?? '3000000000';
        $direccion = [
            'street1' => $negocio->address ?? 'Calle 1', 'street2' => '', 'city' => 'Barranquilla', 'zip_code' => '080001',
            'province' => 'Atlántico', 'country' => 'CO', 'phone' => $telefono,
        ];
        $cliente = [
            'name' => $negocio->name ?? 'Cliente del mostrador',
            'phone' => $telefono,
            'email' => $dueno->email ?? 'correo@ejemplo.com',
        ];

        $pago = $this->pasarela->abrir(
            $venta,
            self::PREFIJO,
            'Compra en '.($negocio->name ?? 'el negocio'),
            PagoEnLinea::QR,
            $cliente + ['billing_address' => $direccion],
            $cliente + ['person_type' => 'NATURAL_PERSON', 'document_type' => 'CEDULA', 'document_number' => '1234567890',
                'billing_address' => $direccion],
            ['name' => 'QR', 'qr_format' => 'BOLD_BASE64'],
            // Bold exige entre 2 y 60 caracteres en el valor.
            ['key' => 'venta_mostrador', 'value' => self::PREFIJO.$venta->id],
        );

        if ($pago->qr_payload === null) {
            throw new RuntimeException('Bold no devolvió el código QR.');
        }

        return $pago;
    }

    // Para cuando el aviso no llega o tarda: la pantalla consulta cada pocos segundos.
    public function consultar(OrdersSales $venta): void
    {
        $intento = $this->intentoEsperando($venta);

        if ($intento === null) {
            return;
        }

        try {
            $this->confirmacion->aplicar($intento, $this->bold->checkPayment($intento->provider_reference));
        } catch (FalloDeLaPasarela $e) {
            Log::warning('Bold no pudo informar del pago del mostrador', ['venta' => $venta->id, 'codigo' => $e->codigo()]);
        }
    }

    // El vecino no pagó: el pago, el intento y la venta se anulan; el kardex no se había tocado.
    public function cancelar(OrdersSales $venta, ?int $porQuien): void
    {
        DB::transaction(function () use ($venta, $porQuien) {
            $fresca = OrdersSales::whereKey($venta->id)->lockForUpdate()->first();

            if ($fresca === null || $fresca->status !== 'pending') {
                return;
            }

            DB::table('payments')->where('sale_id', $fresca->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            DB::table('payment_transactions')->where('sale_id', $fresca->id)->where('status', 'pending')->update(['status' => 'cancelled']);
            DB::table('payment_intents')->where('sale_id', $fresca->id)->whereIn('status', ['pending', 'active'])
                ->update(['status' => 'cancelled']);
            // Sirve también para el datáfono del mostrador: la misma venta abierta, otro medio.
            $conDatafono = DB::table('payments')->where('sale_id', $fresca->id)->where('payment_method_id', PagoEnLinea::DATAFONO)->exists();
            $fresca->forceFill([
                'status' => 'cancelled',
                'cancelled_at' => now(),
                'cancellation_reason' => $conDatafono ? 'No se pagó con el datáfono' : 'No se pagó con QR',
                'cancelled_by' => $porQuien,
            ])->save();
        });
    }

    private function intentoEsperando(OrdersSales $venta): ?PaymentIntent
    {
        $pago = Payment::where('sale_id', $venta->id)->where('status', 'pending')->whereNotNull('payment_intent_id')
            ->orderByDesc('id')->first();

        return $pago === null ? null : PaymentIntent::find($pago->payment_intent_id);
    }
}
