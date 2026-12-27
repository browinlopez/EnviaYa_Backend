<?php

declare(strict_types=1);

namespace App\Http\Resources\Pagos;

use App\Models\Order\OrdersSales;
use App\Models\Payment\BoldTerminal;
use App\Models\Payment\Payment;
use App\Models\Payment\PaymentIntent;
use App\Support\Pesos;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

// Lo mismo para la tienda y para el domiciliario: el cobro vivo y los datáfonos con que se cobra.
/** @property OrdersSales $resource */
class CobroConDatafonoResource extends JsonResource
{
    public static $wrap = null;

    /** @param Collection<int, BoldTerminal> $datafonos */
    public function __construct(OrdersSales $venta, private readonly ?Payment $pago, private readonly Collection $datafonos)
    {
        parent::__construct($venta);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'order_id' => (int) $this->resource->id,
            'datafonos' => $this->datafonos->map(fn (BoldTerminal $d) => $d->forma())->values()->all(),
            'cobro' => $this->pago === null ? null : $this->cobro($this->pago),
        ];
    }

    /** @return array<string, mixed> */
    private function cobro(Payment $pago): array
    {
        $intento = $pago->payment_intent_id === null ? null : PaymentIntent::find($pago->payment_intent_id);
        $datafono = is_array($intento?->payload['datafono'] ?? null) ? $intento->payload['datafono'] : null;
        $nombre = $datafono['name'] ?? 'el datáfono';
        // Los cobros de antes no lo guardaban: ahí el cliente escogía en el datáfono.
        $medio = in_array($intento?->payload['medio'] ?? null, ['qr', 'tarjeta'], true) ? $intento->payload['medio'] : null;

        return [
            'payment_id' => (int) $pago->id,
            'amount' => (float) $pago->amount,
            'status' => $pago->status,
            'paid' => $pago->status === 'succeeded',
            'reference' => $intento?->provider_reference,
            'datafono' => $datafono,
            'medio' => $medio,
            'sent_at' => $pago->created_at?->toIso8601String(),
            'message' => match ($pago->status) {
                'succeeded' => 'Pagado con datáfono.',
                'failed' => 'El datáfono rechazó el pago. Puedes reenviarlo o cobrar en efectivo.',
                'cancelled' => 'Este cobro se anuló.',
                default => "Enviado a {$nombre}: ".Pesos::texto((float) $pago->amount).match ($medio) {
                    'tarjeta' => '. El cliente paga con tarjeta en el datáfono.',
                    'qr' => '. El cliente paga con el QR que sale en el datáfono.',
                    default => '. El cliente escoge tarjeta, QR o Nequi.',
                },
            },
        ];
    }
}
